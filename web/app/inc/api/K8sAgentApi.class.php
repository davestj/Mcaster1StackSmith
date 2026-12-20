<?php
/**
 * K8sAgentApi — endpoints for stacksmith-k8-agent (Phase C).
 * Endpoint: /api/k8s-agent/v1/
 *
 * Actions:
 *   agent_register     POST  — first-time handshake; agent presents bootstrap token, gets long-lived token back
 *   agent_heartbeat    POST  — every 30s; updates last_seen, nodes_total/ready, uptime
 *   agent_state        GET   — returns aggregated cluster summary from latest agent rows (per cluster)
 *   agent_manifest     GET   — renders the kubectl-applyable YAML for the install wizard
 *
 * Phase C-2 status: register + heartbeat are implemented as JSON stubs that record to DB;
 * agent_state aggregates; agent_manifest is a static template render.
 *
 * NOTE: This skeleton uses bearer-token auth on the bootstrap path (token stored in shared/secrets
 * or rotated at install time). mTLS verification is added in Phase C-3 once StackSmith side
 * has a CA to mint client certs from.
 */

require_once __DIR__ . '/ApiBase.class.php';

class K8sAgentApi extends ApiBase {

    /**
     * Override the default session-auth gate. Agent endpoints (register, heartbeat)
     * authenticate via Bearer tokens, not session cookies. The agent_state and
     * agent_manifest endpoints still require session auth (they're admin UI calls).
     */
    public function run(): void {
        $this->method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $this->action = $_GET['action'] ?? $_GET['api'] ?? '';

        $bearerActions = ['agent_register', 'agent_heartbeat'];
        if (in_array($this->action, $bearerActions, true)) {
            // Skip session auth — bearer token verified inside the handler.
            $this->user = null;
        } else {
            $this->user = ss_current_user();
            if (!$this->user) { $this->error('unauthorized', 401); return; }
        }

        if (in_array($this->method, ['POST','PUT','PATCH'], true)) {
            $raw = file_get_contents('php://input');
            $this->input = json_decode($raw, true);
        }

        if (!$this->action) { $this->error('missing action parameter', 400); return; }
        $this->handle();
    }

    protected function handle(): void {
        match ($this->action) {
            'agent_register'   => $this->agentRegister(),
            'agent_heartbeat'  => $this->agentHeartbeat(),
            'agent_state'      => $this->agentState(),
            'agent_manifest'   => $this->agentManifest(),
            // Session-auth admin endpoints (added 2026-04-29)
            'issue_bootstrap'  => $this->issueBootstrap(),
            'render_install'   => $this->renderInstall(),
            default            => $this->error('unknown action: ' . $this->action),
        };
    }

    /**
     * Issue a one-shot bootstrap token for a cluster. Plaintext is shown ONCE.
     * The agent's ConfigMap embeds this token; the agent presents it on first
     * agent_register call and gets a long-lived token in return.
     */
    private function issueBootstrap(): void {
        if (!$this->requirePost()) return;
        $cid     = (int)($this->input['cluster_id'] ?? 0);
        $hours   = (int)($this->input['expires_hours'] ?? 24);
        $note    = trim($this->input['note'] ?? '');
        if ($cid <= 0)            { $this->error('cluster_id required', 400); return; }
        if ($hours < 1 || $hours > 168) { $this->error('expires_hours 1..168', 400); return; }
        $cluster = db_row("SELECT id, name FROM k8s_clusters WHERE id=?", [$cid]);
        if (!$cluster)            { $this->error('cluster not found', 404); return; }

        // 32 random bytes → 64 hex chars
        $token  = bin2hex(random_bytes(32));
        $prefix = substr($token, 0, 8);
        $hash   = password_hash($token, PASSWORD_BCRYPT, ['cost' => 10]);
        $userId = is_array($this->user) ? ($this->user['id'] ?? null) : null;

        db_run("INSERT INTO k8s_bootstrap_tokens
                (cluster_id, token_prefix, token_hash, expires_at, note, created_by)
                VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR), ?, ?)",
               [$cid, $prefix, $hash, $hours, $note ?: null, $userId]);

        $this->audit('k8s_agent.bootstrap_issue', 'cluster', $cluster['name'],
                     "Issued {$hours}h bootstrap token for {$cluster['name']}");

        $this->json([
            'ok'           => true,
            'cluster'      => $cluster['name'],
            'token'        => $token,
            'token_prefix' => $prefix,
            'expires_in_h' => $hours,
            'note'         => 'Store this token now — it will not be shown again.',
        ]);
    }

    /**
     * Render the kubectl-apply install bundle for a cluster, with the bootstrap
     * token + image registry baked in. Returns JSON {yaml: "..."} so the UI can
     * show a copy-paste block. Token must be passed in (the issuer keeps a copy
     * in memory after issue_bootstrap returned it).
     */
    private function renderInstall(): void {
        $cid     = (int)($_GET['cluster_id'] ?? 0);
        $token   = $_GET['token']   ?? '';
        $image   = $_GET['image']   ?? 'registry-west.mcaster1.com/mcaster1/stacksmith-k8-agent:0.0.1';
        if ($cid <= 0 || $token === '') { $this->error('cluster_id and token required', 400); return; }
        $cluster = db_row("SELECT id, name FROM k8s_clusters WHERE id=?", [$cid]);
        if (!$cluster) { $this->error('cluster not found', 404); return; }

        $base = (isset($_SERVER['HTTPS']) ? 'https://' : 'http://')
              . ($_SERVER['HTTP_HOST'] ?? 'stacksmith.mcaster1.com');

        $yaml = $this->renderInstallYaml($cluster['id'], $cluster['name'], $token, $base, $image);
        $this->json(['ok' => true, 'cluster' => $cluster['name'], 'yaml' => $yaml]);
    }

    /** Build the multi-document YAML bundle. Kept here so the UI + a `mc1ctl agent install` CLI can share it. */
    private function renderInstallYaml(int $cid, string $cname, string $token, string $baseUrl, string $image): string {
        // Single-document config map + DS in one stream. The agent reads
        // /etc/stacksmith-k8-agent/agent.yaml from a projected ConfigMap.
        $cfg = <<<YAML
cluster_id: {$cid}
cluster_name: {$cname}
stacksmith:
  base_url: "{$baseUrl}"
  bootstrap_token: "{$token}"
  insecure_skip_verify: false
api:
  bind_addr: "0.0.0.0"
  port: 31430
prometheus:
  discover: true
YAML;

        $cfgIndented = preg_replace('/^/m', '    ', $cfg); // 4-space indent for embedded ConfigMap data

        return <<<YAML
---
apiVersion: v1
kind: Namespace
metadata:
  name: stacksmith
---
apiVersion: v1
kind: ServiceAccount
metadata:
  name: stacksmith-k8-agent
  namespace: stacksmith
---
apiVersion: rbac.authorization.k8s.io/v1
kind: ClusterRole
metadata:
  name: stacksmith-k8-agent
rules:
  - apiGroups: [""]
    resources: ["nodes", "pods", "events", "services", "configmaps", "namespaces", "persistentvolumeclaims"]
    verbs: ["get", "list", "watch"]
  - apiGroups: ["apps"]
    resources: ["deployments", "statefulsets", "daemonsets", "replicasets"]
    verbs: ["get", "list", "watch"]
---
apiVersion: rbac.authorization.k8s.io/v1
kind: ClusterRoleBinding
metadata:
  name: stacksmith-k8-agent
roleRef:
  apiGroup: rbac.authorization.k8s.io
  kind: ClusterRole
  name: stacksmith-k8-agent
subjects:
  - kind: ServiceAccount
    name: stacksmith-k8-agent
    namespace: stacksmith
---
apiVersion: v1
kind: ConfigMap
metadata:
  name: stacksmith-k8-agent-config
  namespace: stacksmith
data:
  agent.yaml: |
{$cfgIndented}
---
apiVersion: apps/v1
kind: DaemonSet
metadata:
  name: stacksmith-k8-agent
  namespace: stacksmith
spec:
  selector:
    matchLabels: { app.kubernetes.io/name: stacksmith-k8-agent }
  template:
    metadata:
      labels: { app.kubernetes.io/name: stacksmith-k8-agent }
    spec:
      serviceAccountName: stacksmith-k8-agent
      hostNetwork: false
      tolerations:
        - key: node-role.kubernetes.io/control-plane
          operator: Exists
          effect: NoSchedule
      containers:
        - name: agent
          image: {$image}
          imagePullPolicy: IfNotPresent
          args: ["-c", "/etc/stacksmith-k8-agent/agent.yaml"]
          env:
            - name: NODE_NAME
              valueFrom: { fieldRef: { fieldPath: spec.nodeName } }
          ports:
            - { name: api, containerPort: 31430, protocol: TCP }
          resources:
            requests: { cpu: 50m,  memory: 64Mi }
            limits:   { cpu: 200m, memory: 256Mi }
          volumeMounts:
            - { name: config, mountPath: /etc/stacksmith-k8-agent, readOnly: true }
      volumes:
        - name: config
          configMap:
            name: stacksmith-k8-agent-config
YAML;
    }

    private function bearerToken(): string {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (str_starts_with($h, 'Bearer ')) return trim(substr($h, 7));
        return '';
    }

    /**
     * Agent first-time register. Replaces bootstrap token with a long-lived token.
     */
    private function agentRegister(): void {
        if (!$this->requirePost()) return;
        $cid       = $this->paramInt('cluster_id');
        $agentId   = $this->paramRequired('agent_id');
        $nodeName  = $this->paramRequired('node_name');
        $version   = $this->param('version', '?');
        $endpoint  = $this->param('endpoint', '');
        $promPres  = (int)($this->input['prometheus_present'] ?? 0);
        $promURL   = $this->param('prometheus_url', '');

        // Verify bootstrap token — two paths:
        //  1. New: per-cluster k8s_bootstrap_tokens row (one-shot, expiring).
        //  2. Legacy: shared STACKSMITH_K8S_AGENT_BOOTSTRAP_TOKEN env value (kept
        //     for Phase C-2 deployments still in the wild).
        $tok = $this->bearerToken();
        if (!$tok) { $this->error('missing bootstrap token', 401); return; }

        // Bootstrap tokens are multi-use within max_uses (so a DaemonSet's N pods can
        // each register with the same token). Token is invalidated on first use only
        // when max_uses=1 (legacy single-use semantic) — set max_uses to the cluster's
        // node count when issuing.
        $consumedRow = null;
        if (strlen($tok) >= 16) {
            $prefix = substr($tok, 0, 8);
            $rows   = db_rows("SELECT * FROM k8s_bootstrap_tokens
                               WHERE token_prefix=? AND cluster_id=?
                                 AND expires_at > NOW()
                                 AND use_count < max_uses",
                              [$prefix, $cid]);
            foreach ($rows as $row) {
                if (password_verify($tok, $row['token_hash'])) { $consumedRow = $row; break; }
            }
        }

        if (!$consumedRow) {
            // Legacy fallback
            $expected = getenv('STACKSMITH_K8S_AGENT_BOOTSTRAP_TOKEN') ?: '';
            if (!$expected || !hash_equals($expected, $tok)) {
                $this->error('invalid or expired bootstrap token', 401);
                return;
            }
        } else {
            // Increment use_count atomically; mark consumed_at on the LAST use.
            db_run("UPDATE k8s_bootstrap_tokens
                    SET use_count = use_count + 1,
                        consumed_at = IF(use_count + 1 >= max_uses, NOW(), consumed_at),
                        consumed_by_ip = ?
                    WHERE id=?",
                   [$_SERVER['REMOTE_ADDR'] ?? '', $consumedRow['id']]);
        }

        // Mint a long-lived token (32 bytes hex) that the agent will use for heartbeats.
        $longToken = bin2hex(random_bytes(32));
        $longHash  = hash('sha256', $longToken);
        $bootHash  = hash('sha256', $tok);

        db_run("INSERT INTO k8s_cluster_agents
                (cluster_id, agent_id, node_name, endpoint_url, bootstrap_token_hash, long_token_hash,
                 agent_version, prometheus_present, prometheus_endpoint, last_seen, registered_at)
                VALUES (?,?,?,?,?,?,?,?,?,NOW(),NOW())
                ON DUPLICATE KEY UPDATE
                    node_name=VALUES(node_name),
                    endpoint_url=VALUES(endpoint_url),
                    long_token_hash=VALUES(long_token_hash),
                    agent_version=VALUES(agent_version),
                    prometheus_present=VALUES(prometheus_present),
                    prometheus_endpoint=VALUES(prometheus_endpoint),
                    last_seen=NOW()",
            [$cid, $agentId, $nodeName, $endpoint, $bootHash, $longHash,
             $version, $promPres, $promURL]);

        $this->audit('k8s_agent.register', 'agent', $agentId, "node={$nodeName} version={$version}");

        $this->json([
            'agent_id' => $agentId,
            'token'    => $longToken,
            'endpoint' => $endpoint,
        ]);
    }

    /**
     * Heartbeat — bearer-auth via long-lived token. Updates last_seen + node counts.
     */
    private function agentHeartbeat(): void {
        if (!$this->requirePost()) return;
        $cid       = $this->paramInt('cluster_id');
        $agentId   = $this->paramRequired('agent_id');
        $version   = $this->param('version', '?');
        $total     = $this->paramInt('nodes_total');
        $ready     = $this->paramInt('nodes_ready');
        $uptime    = $this->paramInt('uptime_secs');

        $tok = $this->bearerToken();
        if (!$tok) { $this->error('missing token', 401); return; }
        $hash = hash('sha256', $tok);
        $row  = db_row("SELECT id FROM k8s_cluster_agents WHERE cluster_id=? AND agent_id=? AND long_token_hash=?",
            [$cid, $agentId, $hash]);
        if (!$row) { $this->error('invalid token', 401); return; }

        db_run("UPDATE k8s_cluster_agents
                SET nodes_total=?, nodes_ready=?, uptime_secs=?, agent_version=?, last_seen=NOW()
                WHERE id=?",
            [$total, $ready, $uptime, $version, $row['id']]);

        db_run("INSERT INTO k8s_agent_heartbeat_log
                (cluster_id, agent_id, nodes_total, nodes_ready, uptime_secs)
                VALUES (?,?,?,?,?)",
            [$cid, $agentId, $total, $ready, $uptime]);

        $this->json(['ok' => true, 'ts' => date('c')]);
    }

    /**
     * Aggregate state across all agents on a cluster.
     */
    private function agentState(): void {
        $cid = $this->paramInt('cluster_id');
        $agents = db_rows("SELECT agent_id, node_name, agent_version, last_seen, nodes_total, nodes_ready,
                           prometheus_present, prometheus_endpoint, endpoint_url, uptime_secs
                           FROM k8s_cluster_agents WHERE cluster_id=? ORDER BY node_name", [$cid]);
        // Cluster-level summary uses the freshest agent for nodes_total/ready (they should agree).
        $latest = $agents[0] ?? null;
        $this->json([
            'cluster_id'        => $cid,
            'agent_count'       => count($agents),
            'agents'            => $agents,
            'cluster_nodes_total'   => $latest['nodes_total'] ?? null,
            'cluster_nodes_ready'   => $latest['nodes_ready'] ?? null,
            'prometheus_present' => $latest && (int)$latest['prometheus_present'] === 1,
        ]);
    }

    /**
     * Render the kubectl-applyable manifest with a fresh bootstrap token baked in.
     * UI uses this for the "Install Agent" one-click flow.
     */
    private function agentManifest(): void {
        if (!$this->requireAdmin()) return;
        $cid = $this->paramInt('cluster_id');
        $row = db_row("SELECT * FROM k8s_clusters WHERE id=?", [$cid]);
        if (!$row) { $this->error('cluster not found', 404); return; }

        // Mint a one-time bootstrap token; persist its hash into the cluster row for
        // single-use verification on the agent's first /agent_register call.
        $bootstrap = bin2hex(random_bytes(24));
        $hash      = hash('sha256', $bootstrap);
        db_run("UPDATE k8s_clusters SET last_status_msg=CONCAT('agent_bootstrap_hash=', ?) WHERE id=?",
            [$hash, $cid]);  // TODO C-3: dedicated column

        // Load the YAML template and string-replace placeholders.
        $tpl = @file_get_contents('/opt/stacksmith/agent-k8s/deploy/daemonset.yaml');
        $rbac = @file_get_contents('/opt/stacksmith/agent-k8s/deploy/rbac.yaml');
        if (!$tpl || !$rbac) { $this->error('manifest template missing — install agent-k8s/ first', 500); return; }
        $rendered = $rbac . "\n---\n" . str_replace(
            ['cluster_id: 0  # REPLACE_AT_BOOTSTRAP', '"REPLACE_AT_BOOTSTRAP"'],
            ['cluster_id: ' . $cid,                      '"' . $bootstrap . '"'],
            $tpl
        );

        // Return as YAML so `kubectl apply -f -` works directly.
        header_remove('Content-Type');
        header('Content-Type: application/yaml; charset=UTF-8');
        echo $rendered;
        exit;
    }
}

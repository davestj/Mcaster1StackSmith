<?php
/**
 * SsPeersApi — federation endpoint surface.
 *
 * Two distinct call paths:
 *   1. Session-authenticated UI calls from the local operator (manage peers,
 *      issue tokens, force a pull, browse cached snapshots).
 *   2. Bearer-token reads FROM peers — these are read-only and scope-checked
 *      against ss_api_tokens.
 *
 * The same StackSmith instance is BOTH a master (session-auth UI) and a leaf
 * (bearer-auth API) for every other StackSmith we federate with — symmetric
 * peering, no hierarchy.
 */

require_once __DIR__ . '/ApiBase.class.php';

class SsPeersApi extends ApiBase {

    /** Actions that are reachable by peers via bearer token (read-only). */
    private const PEER_READ_ACTIONS = [
        'remote-clusters',
        'remote-cluster-health',
        'remote-cluster-agents',
        'remote-agents',
        'remote-ping',
    ];

    /** Actions only the local operator can hit (session-auth required). */
    private const ADMIN_ACTIONS = [
        'list-peers',
        'add-peer',
        'remove-peer',
        'pull-peer',
        'cached-clusters',
        'list-tokens',
        'issue-token',
        'revoke-token',
    ];

    private ?array $tokenRow = null;   // ss_api_tokens row when bearer-auth was used

    public function run(): void {
        $this->method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $this->action = $_GET['action'] ?? $_GET['api'] ?? '';

        // Bearer first — peers send Authorization: Bearer <token>
        $bearer = $this->extractBearer();
        if ($bearer !== null && in_array($this->action, self::PEER_READ_ACTIONS, true)) {
            $row = $this->verifyBearer($bearer);
            if (!$row) { $this->error('unauthorized', 401); return; }
            if (($row['scope'] ?? 'readonly') !== 'readonly' && ($row['scope'] ?? '') !== 'full') {
                $this->error('forbidden', 403); return;
            }
            $this->tokenRow = $row;
            db_run("UPDATE ss_api_tokens SET last_used_at=NOW(), last_used_ip=? WHERE id=?",
                   [$_SERVER['REMOTE_ADDR'] ?? '', $row['id']]);
        } else {
            // Session-authenticated admin call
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
            // Bearer-auth (peer reads — read-only)
            'remote-ping'           => $this->remotePing(),
            'remote-clusters'       => $this->remoteClusters(),
            'remote-cluster-health' => $this->remoteClusterHealth(),
            'remote-cluster-agents' => $this->remoteClusterAgents(),
            'remote-agents'         => $this->remoteAgents(),

            // Session-auth (local admin)
            'list-peers'            => $this->listPeers(),
            'add-peer'              => $this->addPeer(),
            'remove-peer'           => $this->removePeer(),
            'pull-peer'             => $this->pullPeer(),
            'cached-clusters'       => $this->cachedClusters(),
            'list-tokens'           => $this->listTokens(),
            'issue-token'           => $this->issueToken(),
            'revoke-token'          => $this->revokeToken(),

            default => $this->error('unknown action: ' . $this->action),
        };
    }

    // ── Bearer-auth helpers ──────────────────────────────────────────────

    private function extractBearer(): ?string {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!$h && function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $k => $v) {
                if (strcasecmp($k, 'Authorization') === 0) { $h = $v; break; }
            }
        }
        if (stripos($h, 'Bearer ') !== 0) return null;
        return trim(substr($h, 7));
    }

    private function verifyBearer(string $token): ?array {
        if (strlen($token) < 16) return null;
        $prefix = substr($token, 0, 8);
        $rows = db_rows("SELECT * FROM ss_api_tokens WHERE token_prefix=? AND is_active=1", [$prefix]);
        foreach ($rows as $row) {
            if (password_verify($token, $row['token_hash'])) return $row;
        }
        return null;
    }

    // ── Bearer-callable read endpoints (peers hit these) ─────────────────

    /** Trivially confirm the peer-link is alive. */
    private function remotePing(): void {
        $this->json([
            'ok'           => true,
            'app'          => SS_APP_NAME ?? 'Mcaster1StackSmith',
            'version'      => SS_APP_VERSION ?? null,
            'environment'  => function_exists('ss_env_mode') ? ss_env_mode() : 'unknown',
            'host'         => $_SERVER['HTTP_HOST'] ?? null,
            'time'         => date(DATE_ATOM),
            'token_name'   => $this->tokenRow['name'] ?? null,
        ]);
    }

    /** Sanitised cluster list for peer consumption — no kubeconfig contents. */
    private function remoteClusters(): void {
        $rows = db_rows("
            SELECT id, name, environment, region, libvirt_host, api_server_url,
                   is_active, last_status, last_health_at, server_version,
                   nodes_total, nodes_ready, service_links
            FROM   k8s_clusters
            ORDER  BY environment, name
        ");
        $this->json(['ok' => true, 'rows' => $rows, 'fetched_at' => date(DATE_ATOM)]);
    }

    /** Per-cluster health history (last 50 probes). */
    private function remoteClusterHealth(): void {
        $id    = (int)($_GET['id'] ?? 0);
        if ($id <= 0) { $this->error('id required', 400); return; }
        $rows  = db_rows("SELECT probed_at, status, rtt_ms, nodes_ready, nodes_total, source
                          FROM k8s_cluster_health_log WHERE cluster_id=?
                          ORDER BY probed_at DESC LIMIT 50", [$id]);
        $this->json(['ok' => true, 'cluster_id' => $id, 'rows' => $rows]);
    }

    /** Per-cluster agent list — looked up by cluster NAME so peers don't need our id space. */
    private function remoteClusterAgents(): void {
        $name = (string)($_GET['name'] ?? '');
        if ($name === '') { $this->error('name required', 400); return; }
        $cluster = db_row("SELECT id FROM k8s_clusters WHERE name=?", [$name]);
        if (!$cluster) { $this->json(['ok' => true, 'rows' => []]); return; }
        $rows = db_rows("SELECT agent_id, node_name, agent_version, endpoint_url, last_seen,
                                TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS last_seen_age_s
                         FROM k8s_cluster_agents
                         WHERE cluster_id=?
                         ORDER BY last_seen DESC", [$cluster['id']]);
        $this->json(['ok' => true, 'cluster' => $name, 'rows' => $rows]);
    }

    /** Registered K8s agents per cluster (counts + last heartbeat). */
    private function remoteAgents(): void {
        // k8s_cluster_agents was added in migration 014.
        $rows = db_rows("
            SELECT cluster_id, COUNT(*) AS n_agents,
                   MAX(last_heartbeat_at) AS last_heartbeat
            FROM   k8s_cluster_agents
            GROUP  BY cluster_id
        ");
        $this->json(['ok' => true, 'rows' => $rows]);
    }

    // ── Session-auth admin endpoints ─────────────────────────────────────

    private function listPeers(): void {
        $rows = db_rows("SELECT id, name, base_url, is_active, last_status, last_seen_at,
                                last_error, poll_interval_s, created_at
                         FROM ss_peers ORDER BY name");
        // Mask bearer_token — never echo it back, even to the operator
        $this->json(['rows' => $rows]);
    }

    private function addPeer(): void {
        if ($this->method !== 'POST') { $this->error('POST required', 405); return; }
        $name  = trim($this->input['name']         ?? '');
        $url   = trim($this->input['base_url']     ?? '');
        $token = trim($this->input['bearer_token'] ?? '');
        $ca    = trim($this->input['ca_bundle_path']?? '') ?: null;
        if ($name === '' || $url === '' || $token === '') {
            $this->error('name, base_url and bearer_token required', 400); return;
        }
        if (!preg_match('#^https?://#', $url)) {
            $this->error('base_url must be http(s)://', 400); return;
        }
        db_run("
            INSERT INTO ss_peers (name, base_url, bearer_token, ca_bundle_path)
            VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE
                base_url       = VALUES(base_url),
                bearer_token   = VALUES(bearer_token),
                ca_bundle_path = VALUES(ca_bundle_path),
                is_active      = 1
        ", [$name, $url, $token, $ca]);
        $row = db_row("SELECT id, name, base_url, is_active FROM ss_peers WHERE name=?", [$name]);
        $this->audit('ss_peers.add', 'peer', $name, "Added peer $url");
        $this->json(['ok' => true, 'peer' => $row]);
    }

    private function removePeer(): void {
        if ($this->method !== 'POST') { $this->error('POST required', 405); return; }
        $id = (int)($this->input['id'] ?? 0);
        if ($id <= 0) { $this->error('id required', 400); return; }
        $row = db_row("SELECT name FROM ss_peers WHERE id=?", [$id]);
        db_run("UPDATE ss_peers SET is_active=0 WHERE id=?", [$id]);
        $this->audit('ss_peers.remove', 'peer', $row['name'] ?? (string)$id, "Removed peer");
        $this->ok();
    }

    /** Force a synchronous pull from the named peer. Reuses the puller logic. */
    private function pullPeer(): void {
        if ($this->method !== 'POST') { $this->error('POST required', 405); return; }
        $id = (int)($this->input['id'] ?? 0);
        if ($id <= 0) { $this->error('id required', 400); return; }
        $peer = db_row("SELECT * FROM ss_peers WHERE id=? AND is_active=1", [$id]);
        if (!$peer) { $this->error('peer not found', 404); return; }
        $result = self::pullFromPeer($peer);
        $this->json($result);
    }

    private function cachedClusters(): void {
        $peerId = (int)($_GET['peer_id'] ?? 0);
        $where  = $peerId > 0 ? 'WHERE peer_id=?' : '';
        $args   = $peerId > 0 ? [$peerId] : [];
        $rows   = db_rows("SELECT * FROM ss_peer_cluster_cache $where ORDER BY environment, name", $args);
        $this->json(['rows' => $rows]);
    }

    private function listTokens(): void {
        $rows = db_rows("SELECT id, name, token_prefix, scope, is_active,
                                last_used_at, last_used_ip, created_at
                         FROM ss_api_tokens ORDER BY created_at DESC");
        $this->json(['rows' => $rows]);
    }

    /**
     * Issue a fresh bearer token. Plaintext is shown ONCE in the response;
     * we only persist its bcrypt hash.
     */
    private function issueToken(): void {
        if ($this->method !== 'POST') { $this->error('POST required', 405); return; }
        $name  = trim($this->input['name']  ?? '');
        $scope = $this->input['scope'] ?? 'readonly';
        if ($name === '') { $this->error('name required', 400); return; }
        if (!in_array($scope, ['readonly','full'], true)) { $this->error('scope must be readonly|full', 400); return; }

        // 32 random bytes → 64 hex chars. Prefix = first 8.
        $token  = bin2hex(random_bytes(32));
        $prefix = substr($token, 0, 8);
        $hash   = password_hash($token, PASSWORD_BCRYPT, ['cost' => 10]);

        db_run("INSERT INTO ss_api_tokens (name, token_prefix, token_hash, scope, is_active)
                VALUES (?,?,?,?,1)
                ON DUPLICATE KEY UPDATE
                    token_prefix = VALUES(token_prefix),
                    token_hash   = VALUES(token_hash),
                    scope        = VALUES(scope),
                    is_active    = 1",
               [$name, $prefix, $hash, $scope]);

        $this->audit('ss_token.issue', 'token', $name, "Issued $scope token");
        // Plaintext is returned ONCE — never echoed again.
        $this->json([
            'ok'           => true,
            'name'         => $name,
            'scope'        => $scope,
            'token'        => $token,
            'token_prefix' => $prefix,
            'note'         => 'Store this token now — it will not be shown again.',
        ]);
    }

    private function revokeToken(): void {
        if ($this->method !== 'POST') { $this->error('POST required', 405); return; }
        $id = (int)($this->input['id'] ?? 0);
        if ($id <= 0) { $this->error('id required', 400); return; }
        $row = db_row("SELECT name FROM ss_api_tokens WHERE id=?", [$id]);
        db_run("UPDATE ss_api_tokens SET is_active=0 WHERE id=?", [$id]);
        $this->audit('ss_token.revoke', 'token', $row['name'] ?? (string)$id, "Revoked token");
        $this->ok();
    }

    // ── Pull logic — also reused by scripts/ss-peers-puller.php ──────────

    /**
     * Hit a peer's federation API and upsert ss_peer_cluster_cache.
     * Returns ['ok'=>bool, 'rows_seen'=>n, 'rows_changed'=>n, 'duration_ms'=>n, 'error'=>?]
     */
    public static function pullFromPeer(array $peer): array {
        $start  = microtime(true);
        $url    = rtrim($peer['base_url'], '/') . '/api/peers/v1/?api=remote-clusters';
        $opts   = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $peer['bearer_token'],
                'Accept: application/json',
            ],
        ];
        if (!empty($peer['ca_bundle_path']) && is_readable($peer['ca_bundle_path'])) {
            $opts[CURLOPT_CAINFO] = $peer['ca_bundle_path'];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        $duration = (int)((microtime(true) - $start) * 1000);

        if ($body === false || $http >= 400) {
            $status  = $http === 401 ? 'auth_failed' : ($http === 0 ? 'unreachable' : 'error');
            $message = $err ?: ('HTTP ' . $http);
            db_run("UPDATE ss_peers SET last_status=?, last_seen_at=NOW(), last_error=? WHERE id=?",
                   [$status, $message, $peer['id']]);
            db_run("INSERT INTO ss_peer_pull_log (peer_id, duration_ms, status, message)
                    VALUES (?,?,?,?)", [$peer['id'], $duration, $status, $message]);
            return ['ok' => false, 'status' => $status, 'error' => $message,
                    'http' => $http, 'duration_ms' => $duration];
        }

        $payload = json_decode($body, true);
        $rows = $payload['rows'] ?? [];
        $rowsSeen = count($rows);
        $rowsChanged = 0;

        foreach ($rows as $r) {
            $remoteId = (int)($r['id'] ?? 0);
            if ($remoteId <= 0) continue;
            $serviceLinks = isset($r['service_links']) && is_string($r['service_links'])
                ? $r['service_links']
                : (isset($r['service_links']) ? json_encode($r['service_links']) : null);

            db_run("
                INSERT INTO ss_peer_cluster_cache (
                    peer_id, remote_id, name, environment, region, libvirt_host,
                    api_server_url, is_active, last_status, server_version,
                    nodes_total, nodes_ready, service_links, raw_json, fetched_at
                ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
                ON DUPLICATE KEY UPDATE
                    name           = VALUES(name),
                    environment    = VALUES(environment),
                    region         = VALUES(region),
                    libvirt_host   = VALUES(libvirt_host),
                    api_server_url = VALUES(api_server_url),
                    is_active      = VALUES(is_active),
                    last_status    = VALUES(last_status),
                    server_version = VALUES(server_version),
                    nodes_total    = VALUES(nodes_total),
                    nodes_ready    = VALUES(nodes_ready),
                    service_links  = VALUES(service_links),
                    raw_json       = VALUES(raw_json),
                    fetched_at     = NOW()
            ", [
                $peer['id'], $remoteId,
                $r['name']           ?? '',
                $r['environment']    ?? 'unknown',
                $r['region']         ?? null,
                $r['libvirt_host']   ?? null,
                $r['api_server_url'] ?? null,
                isset($r['is_active']) ? (int)$r['is_active'] : null,
                $r['last_status']    ?? null,
                $r['server_version'] ?? null,
                isset($r['nodes_total']) ? (int)$r['nodes_total'] : null,
                isset($r['nodes_ready']) ? (int)$r['nodes_ready'] : null,
                $serviceLinks,
                json_encode($r),
            ]);

            // Also mirror cluster status into the LOCAL k8s_clusters row (matched by name)
            // so public-cloud.php on this side renders fresh status pulled via federation.
            // Only updates the read-only status columns — never touches credentials,
            // kubeconfig_path, or the local row's name/environment/region/libvirt_host
            // (which are seeded by migration 016 and may have local annotations).
            if (!empty($r['name'])) {
                db_run("UPDATE k8s_clusters
                        SET last_status=?, last_health_at=NOW(),
                            server_version=COALESCE(?, server_version),
                            nodes_total=?, nodes_ready=?
                        WHERE name=?",
                       [
                           $r['last_status']    ?? null,
                           $r['server_version'] ?? null,
                           isset($r['nodes_total']) ? (int)$r['nodes_total'] : null,
                           isset($r['nodes_ready']) ? (int)$r['nodes_ready'] : null,
                           $r['name'],
                       ]);
            }
            $rowsChanged++;
        }

        db_run("UPDATE ss_peers SET last_status='ok', last_seen_at=NOW(), last_error=NULL WHERE id=?",
               [$peer['id']]);
        db_run("INSERT INTO ss_peer_pull_log (peer_id, duration_ms, rows_seen, rows_changed, status)
                VALUES (?,?,?,?,'ok')", [$peer['id'], $duration, $rowsSeen, $rowsChanged]);

        return [
            'ok'           => true,
            'status'       => 'ok',
            'rows_seen'    => $rowsSeen,
            'rows_changed' => $rowsChanged,
            'duration_ms'  => $duration,
            'http'         => $http,
        ];
    }
}

<?php
/**
 * PodafApi — PODAF (Pod Application Firewall) control plane
 * Endpoint: /api/podaf/v1/
 *
 * "PODAF" coined by Dave St. John. Manages the mc1bd-agent fleet (Go binary)
 * deployed as K8s DaemonSets, pod sidecars, and VM-level log/WAF shippers.
 * Talks to BackDraft hubs (registered in podaf_hubs) to sync agent state,
 * push policies, and pull events.
 *
 * JSON-only. NEVER outputs HTML. NEVER includes header.php.
 */
require_once __DIR__ . '/ApiBase.class.php';

class PodafApi extends ApiBase {

    protected function handle(): void {
        match ($this->action) {
            // Hub management
            'hubs'              => $this->listHubs(),
            'hub-get'           => $this->getHub(),
            'hub-save'          => $this->saveHub(),
            'hub-delete'        => $this->deleteHub(),
            'hub-sync'          => $this->syncHub(),

            // Agent fleet
            'agents'            => $this->listAgents(),
            'agent-get'         => $this->getAgent(),
            'agent-disable'     => $this->setAgentStatus('disabled'),
            'agent-revoke'      => $this->setAgentStatus('revoked'),
            'agent-enroll-token'=> $this->mintEnrollToken(),

            // Policies
            'policies'          => $this->listPolicies(),
            'policy-get'        => $this->getPolicy(),
            'policy-save'       => $this->savePolicy(),
            'policy-delete'     => $this->deletePolicy(),
            'policy-push'       => $this->pushPolicy(),

            // Events / threat stream
            'events'            => $this->listEvents(),
            'events-summary'    => $this->eventsSummary(),

            // Stats (for dashboard cards)
            'stats'             => $this->stats(),

            default             => $this->error('unknown action: ' . $this->action),
        };
    }

    // ----- Hubs --------------------------------------------------------------

    private function listHubs(): void {
        $rows = db_rows("SELECT id, name, base_url, environment, enabled,
                                last_synced_at, last_sync_status, last_sync_error
                         FROM podaf_hubs ORDER BY name");
        $this->json(['hubs' => $rows, 'total' => count($rows)]);
    }

    private function getHub(): void {
        $id = $this->paramInt('id', 0);
        if (!$id) { $this->error('id required'); return; }
        $hub = db_row("SELECT * FROM podaf_hubs WHERE id = ?", [$id]);
        if (!$hub) { $this->error('hub not found', 404); return; }
        $this->json($hub);
    }

    private function saveHub(): void {
        if (!$this->requirePost()) return;
        $id      = $this->paramInt('id', 0);
        $name    = $this->paramRequired('name'); if (!$name) return;
        $baseUrl = $this->paramRequired('base_url'); if (!$baseUrl) return;
        $env     = $this->param('environment', 'homelab');
        $enabled = $this->paramInt('enabled', 1) ? 1 : 0;

        if ($id) {
            db_exec("UPDATE podaf_hubs SET name=?, base_url=?, environment=?, enabled=? WHERE id=?",
                    [$name, $baseUrl, $env, $enabled, $id]);
        } else {
            db_exec("INSERT INTO podaf_hubs (name, base_url, environment, enabled) VALUES (?,?,?,?)",
                    [$name, $baseUrl, $env, $enabled]);
            $id = (int) db_last_insert_id();
        }
        $this->json(['ok' => true, 'id' => $id]);
    }

    private function deleteHub(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramInt('id', 0);
        if (!$id) { $this->error('id required'); return; }
        db_exec("DELETE FROM podaf_hubs WHERE id = ?", [$id]);
        $this->json(['ok' => true]);
    }

    /**
     * Sync agent list from a hub's GET /agent/v1/agents and mirror into
     * podaf_agents. Marks agents as "stale" if their last_seen_at is older
     * than the stale window (default 180s, can be overridden per-request).
     */
    private function syncHub(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramInt('id', 0);
        if (!$id) { $this->error('id required'); return; }
        $hub = db_row("SELECT * FROM podaf_hubs WHERE id = ?", [$id]);
        if (!$hub) { $this->error('hub not found', 404); return; }
        if (!$hub['enabled']) { $this->error('hub is disabled'); return; }

        $staleAfter = $this->paramInt('stale_after_secs', 180);
        $res = $this->hubRequest($hub, 'GET', '/agent/v1/agents', null);
        if (!$res['ok']) {
            db_exec("UPDATE podaf_hubs SET last_synced_at = NOW(),
                                           last_sync_status = 'error',
                                           last_sync_error = ?
                     WHERE id = ?", [substr($res['error'] ?? 'request failed', 0, 500), $id]);
            $this->error('hub sync failed: ' . ($res['error'] ?? 'unknown'), 502);
            return;
        }

        $payload = $res['json'] ?? [];
        $agents  = is_array($payload) && isset($payload['data']) ? $payload['data'] : $payload;
        if (!is_array($agents)) $agents = [];

        $upserted = 0;
        foreach ($agents as $a) {
            if (empty($a['agent_id'])) continue;
            db_exec("
                INSERT INTO podaf_agents
                    (agent_id, hub_endpoint, hostname, mode, version, os, arch,
                     cluster, namespace, pod, node, cert_fingerprint,
                     last_seen_at, enrolled_at,
                     events_ingested, threats_ingested, rules_rev_applied, status)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE
                    hub_endpoint = VALUES(hub_endpoint),
                    hostname     = VALUES(hostname),
                    mode         = VALUES(mode),
                    version      = VALUES(version),
                    os           = VALUES(os),
                    arch         = VALUES(arch),
                    cluster      = VALUES(cluster),
                    namespace    = VALUES(namespace),
                    pod          = VALUES(pod),
                    node         = VALUES(node),
                    cert_fingerprint = VALUES(cert_fingerprint),
                    last_seen_at     = VALUES(last_seen_at),
                    events_ingested  = VALUES(events_ingested),
                    threats_ingested = VALUES(threats_ingested),
                    rules_rev_applied= VALUES(rules_rev_applied),
                    status           = VALUES(status)
            ", [
                $a['agent_id'],
                $hub['base_url'],
                $a['hostname']    ?? '',
                $a['mode']        ?? 'shipper',
                $a['version']     ?? '',
                $a['os']          ?? '',
                $a['arch']        ?? '',
                $a['cluster']     ?? '',
                $a['namespace']   ?? '',
                $a['pod']         ?? '',
                $a['node']        ?? '',
                $a['cert_fingerprint'] ?? '',
                $a['last_seen_at'] ?: null,
                $a['enrolled_at']  ?: null,
                (int)($a['events_ingested']  ?? 0),
                (int)($a['threats_ingested'] ?? 0),
                (int)($a['rules_rev_applied']?? 0),
                $a['status'] ?? 'active',
            ]);
            $upserted++;
        }

        // Roll up stale agents for this hub that didn't heartbeat recently.
        db_exec("UPDATE podaf_agents
                 SET status = 'stale'
                 WHERE hub_endpoint = ?
                   AND status IN ('active','pending')
                   AND last_seen_at < DATE_SUB(NOW(), INTERVAL ? SECOND)", [$hub['base_url'], $staleAfter]);

        db_exec("UPDATE podaf_hubs SET last_synced_at = NOW(),
                                       last_sync_status = 'ok',
                                       last_sync_error = NULL
                 WHERE id = ?", [$id]);

        $this->json([
            'ok'       => true,
            'hub'      => $hub['name'],
            'upserted' => $upserted,
            'stale_window_secs' => $staleAfter,
        ]);
    }

    // ----- Agents ------------------------------------------------------------

    private function listAgents(): void {
        $mode    = $this->param('mode', '');
        $status  = $this->param('status', '');
        $cluster = $this->param('cluster', '');
        $where = [];  $args = [];
        if ($mode)    { $where[] = 'mode = ?';    $args[] = $mode; }
        if ($status)  { $where[] = 'status = ?';  $args[] = $status; }
        if ($cluster) { $where[] = 'cluster = ?'; $args[] = $cluster; }
        $sql = 'SELECT id, agent_id, hub_endpoint, hostname, mode, version, os, arch,
                       cluster, namespace, pod, node, last_seen_at, enrolled_at,
                       events_ingested, threats_ingested, rules_rev_applied, status
                FROM podaf_agents';
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY last_seen_at DESC LIMIT 500';
        $this->json(['agents' => db_rows($sql, $args)]);
    }

    private function getAgent(): void {
        $agentId = $this->paramRequired('agent_id'); if (!$agentId) return;
        $row = db_row("SELECT * FROM podaf_agents WHERE agent_id = ?", [$agentId]);
        if (!$row) { $this->error('agent not found', 404); return; }
        $this->json($row);
    }

    private function setAgentStatus(string $newStatus): void {
        if (!$this->requirePost()) return;
        $agentId = $this->paramRequired('agent_id'); if (!$agentId) return;
        db_exec("UPDATE podaf_agents SET status = ? WHERE agent_id = ?", [$newStatus, $agentId]);
        // TODO: also POST to hub's /agent/v1/<agent>/revoke once that hub endpoint exists.
        $this->json(['ok' => true, 'agent_id' => $agentId, 'status' => $newStatus]);
    }

    /**
     * Mint a fresh bootstrap enrollment token for an agent:
     *  1. Ask the hub to cut a token (POST /admin/v1/enroll-token). Falls back
     *     to a locally-generated random token if the hub endpoint isn't
     *     implemented yet — Dave can paste that into the hub's yaml manually.
     *  2. Store the token in Vault under stacksmith/podaf/hubs/{name}/enrollment-token
     *     with a timestamp + TTL.
     *  3. Update the hub's enrollment_token_vault_path pointer.
     *  4. Return masked preview (first/last 4 chars) only — caller never sees the full value twice.
     */
    private function mintEnrollToken(): void {
        if (!$this->requirePost()) return;
        $hubId = $this->paramInt('hub_id', 0);
        if (!$hubId) { $this->error('hub_id required'); return; }
        $ttl = max(60, min(86400, $this->paramInt('ttl_secs', 3600)));
        $hub = db_row("SELECT * FROM podaf_hubs WHERE id = ?", [$hubId]);
        if (!$hub) { $this->error('hub not found', 404); return; }

        $res = $this->hubRequest($hub, 'POST', '/admin/v1/enroll-token', ['ttl_secs' => $ttl]);
        $source = 'hub';
        $token  = $res['ok'] && !empty($res['json']['token']) ? (string)$res['json']['token'] : '';
        if (!$token) {
            // Hub endpoint missing or errored — generate locally. Dave must then
            // apply this value manually via helm values or the yaml.tpl.
            $token  = bin2hex(random_bytes(32));
            $source = 'local';
        }

        $vaultPath = 'stacksmith/podaf/hubs/' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $hub['name']) . '/enrollment-token';
        $vaultOk   = false; $vaultErr = null;
        try {
            $vault = \VaultClient::instance();
            $vaultOk = $vault->write($vaultPath, [
                'token'      => $token,
                'ttl_secs'   => $ttl,
                'minted_at'  => date('c'),
                'minted_by'  => $this->user['username'] ?? 'unknown',
                'source'     => $source,
            ]);
        } catch (\Throwable $e) {
            $vaultErr = $e->getMessage();
        }

        if ($vaultOk) {
            db_exec("UPDATE podaf_hubs SET enrollment_token_vault_path = ? WHERE id = ?",
                    [$vaultPath, $hubId]);
        }

        $preview = strlen($token) >= 8
            ? substr($token, 0, 4) . '…' . substr($token, -4)
            : '…';

        $this->json([
            'ok'         => true,
            'hub'        => $hub['name'],
            'source'     => $source,                // 'hub' or 'local'
            'vault_path' => $vaultOk ? $vaultPath : null,
            'vault_error'=> $vaultErr,
            'ttl_secs'   => $ttl,
            'preview'    => $preview,
            // full token returned ONCE — caller must capture it now if Vault unavailable.
            'token'      => $vaultOk ? null : $token,
            'note'       => $source === 'local'
                ? 'hub /admin/v1/enroll-token not available — token was generated locally; apply to hub yaml manually.'
                : null,
        ]);
    }

    // ----- Policies ----------------------------------------------------------

    private function listPolicies(): void {
        $rows = db_rows("SELECT id, name, scope_type, scope_value, waf_mode,
                                threat_threshold, revision, enabled, updated_at
                         FROM podaf_policies ORDER BY name");
        $this->json(['policies' => $rows]);
    }

    private function getPolicy(): void {
        $id = $this->paramInt('id', 0);
        if (!$id) { $this->error('id required'); return; }
        $row = db_row("SELECT * FROM podaf_policies WHERE id = ?", [$id]);
        if (!$row) { $this->error('policy not found', 404); return; }
        $this->json($row);
    }

    private function savePolicy(): void {
        if (!$this->requirePost()) return;
        $id         = $this->paramInt('id', 0);
        $name       = $this->paramRequired('name'); if (!$name) return;
        $desc       = $this->param('description', '');
        $scopeType  = $this->param('scope_type', 'global');
        $scopeValue = $this->param('scope_value', '');
        $mode       = $this->param('waf_mode', 'learning');
        $threshold  = $this->paramInt('threat_threshold', 75);
        $rulesJson  = $this->param('rules_json', null);
        $blJson     = $this->param('blacklist_json', null);
        $enabled    = $this->paramInt('enabled', 1) ? 1 : 0;

        if ($id) {
            db_exec("UPDATE podaf_policies
                     SET name=?, description=?, scope_type=?, scope_value=?,
                         waf_mode=?, threat_threshold=?, rules_json=?, blacklist_json=?,
                         enabled=?, revision = revision + 1
                     WHERE id=?",
                    [$name, $desc, $scopeType, $scopeValue, $mode, $threshold,
                     $rulesJson, $blJson, $enabled, $id]);
        } else {
            db_exec("INSERT INTO podaf_policies
                     (name, description, scope_type, scope_value, waf_mode,
                      threat_threshold, rules_json, blacklist_json, enabled, revision)
                     VALUES (?,?,?,?,?,?,?,?,?,1)",
                    [$name, $desc, $scopeType, $scopeValue, $mode, $threshold,
                     $rulesJson, $blJson, $enabled]);
            $id = (int) db_last_insert_id();
        }
        $this->json(['ok' => true, 'id' => $id]);
    }

    private function deletePolicy(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramInt('id', 0);
        if (!$id) { $this->error('id required'); return; }
        db_exec("DELETE FROM podaf_policies WHERE id = ?", [$id]);
        $this->json(['ok' => true]);
    }

    /**
     * Push a policy revision to every enabled hub. Each hub receives the
     * policy as JSON at POST /admin/v1/policy; the hub then serves it to
     * matching agents on their next /agent/v1/config pull.
     *
     * Per-hub result is captured so partial rollouts are visible in the UI.
     */
    private function pushPolicy(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramInt('id', 0);
        if (!$id) { $this->error('id required'); return; }
        $policy = db_row("SELECT * FROM podaf_policies WHERE id = ?", [$id]);
        if (!$policy) { $this->error('policy not found', 404); return; }

        // Bump revision on every push — agents compare against their stored
        // rules_rev_applied and know to re-apply.
        db_exec("UPDATE podaf_policies SET revision = revision + 1 WHERE id = ?", [$id]);
        $policy['revision']++;

        $hubs = db_rows("SELECT * FROM podaf_hubs WHERE enabled = 1 ORDER BY name");
        $results = [];
        $body = [
            'policy' => [
                'id'               => (int)$policy['id'],
                'name'             => $policy['name'],
                'description'      => $policy['description'] ?? '',
                'scope_type'       => $policy['scope_type'],
                'scope_value'      => $policy['scope_value'] ?? '',
                'waf_mode'         => $policy['waf_mode'],
                'threat_threshold' => (int)$policy['threat_threshold'],
                'rules_json'       => $policy['rules_json'] ?? '',
                'blacklist_json'   => $policy['blacklist_json'] ?? '',
                'revision'         => (int)$policy['revision'],
                'enabled'          => (bool)$policy['enabled'],
                'pushed_at'        => date('c'),
                'pushed_by'        => $this->user['username'] ?? 'unknown',
            ],
        ];

        foreach ($hubs as $hub) {
            $res = $this->hubRequest($hub, 'POST', '/admin/v1/policy', $body);
            $results[] = [
                'hub'      => $hub['name'],
                'ok'       => (bool)$res['ok'],
                'http'     => $res['http'] ?? 0,
                'error'    => $res['error'] ?? null,
            ];
            db_exec("UPDATE podaf_hubs
                     SET last_synced_at = NOW(),
                         last_sync_status = ?,
                         last_sync_error  = ?
                     WHERE id = ?", [
                $res['ok'] ? 'ok' : 'error',
                $res['ok'] ? null : substr($res['error'] ?? 'policy push failed', 0, 500),
                $hub['id'],
            ]);
        }

        $okCount = count(array_filter($results, fn($r) => $r['ok']));
        $this->json([
            'ok'       => $okCount > 0,
            'policy'   => $policy['name'],
            'revision' => (int)$policy['revision'],
            'results'  => $results,
            'summary'  => "$okCount/" . count($hubs) . ' hubs accepted',
        ]);
    }

    // ----- Events ------------------------------------------------------------

    private function listEvents(): void {
        $limit   = min(1000, max(1, $this->paramInt('limit', 100)));
        $agent   = $this->param('agent_id', '');
        $action  = $this->param('action_taken', '');
        $minScore = $this->paramInt('min_score', 0);
        $where = []; $args = [];
        if ($agent)   { $where[] = 'agent_id = ?';      $args[] = $agent; }
        if ($action)  { $where[] = 'action_taken = ?';  $args[] = $action; }
        if ($minScore){ $where[] = 'score >= ?';        $args[] = $minScore; }
        $sql = 'SELECT id, agent_id, occurred_at, site, src_ip, method, path,
                       status, matched_rules, score, action_taken
                FROM podaf_events';
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY occurred_at DESC LIMIT ' . (int)$limit;
        $this->json(['events' => db_rows($sql, $args)]);
    }

    private function eventsSummary(): void {
        // Last 24h rollup — actions × score buckets × top sites/IPs.
        $actions = db_rows("SELECT action_taken, COUNT(*) cnt
                            FROM podaf_events
                            WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                            GROUP BY action_taken");
        $topSites = db_rows("SELECT site, COUNT(*) cnt
                             FROM podaf_events
                             WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                             GROUP BY site ORDER BY cnt DESC LIMIT 10");
        $topIps = db_rows("SELECT src_ip, COUNT(*) cnt, MAX(score) max_score
                           FROM podaf_events
                           WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                           GROUP BY src_ip ORDER BY cnt DESC LIMIT 10");
        $this->json([
            'window_hours' => 24,
            'by_action'    => $actions,
            'top_sites'    => $topSites,
            'top_src_ips'  => $topIps,
        ]);
    }

    // ----- Dashboard stats ---------------------------------------------------

    private function stats(): void {
        $agents = db_row("SELECT
                            COUNT(*) total,
                            SUM(status='active')   active,
                            SUM(status='stale')    stale,
                            SUM(status='pending')  pending,
                            SUM(status='revoked')  revoked
                          FROM podaf_agents");
        $byMode = db_rows("SELECT mode, COUNT(*) cnt FROM podaf_agents GROUP BY mode");
        $hubs   = db_row("SELECT COUNT(*) total, SUM(enabled) enabled FROM podaf_hubs");
        $policies = db_row("SELECT COUNT(*) total, SUM(enabled) enabled FROM podaf_policies");
        $events24h = (int) db_val("SELECT COUNT(*) FROM podaf_events
                                   WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)");
        $threats24h = (int) db_val("SELECT COUNT(*) FROM podaf_events
                                    WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                                      AND action_taken IN ('flag','block','challenge')");
        $this->json([
            'agents'   => $agents,
            'by_mode'  => $byMode,
            'hubs'     => $hubs,
            'policies' => $policies,
            'events_24h'  => $events24h,
            'threats_24h' => $threats24h,
        ]);
    }

    // ----- Hub HTTP helper ---------------------------------------------------

    /**
     * Make an authenticated request to a BackDraft hub.
     *   $method: 'GET' | 'POST' | 'DELETE'
     *   $path:   '/agent/v1/agents' etc.
     *   $body:   associative array — encoded as JSON for POST
     *
     * Auth: pulls bearer token from Vault using $hub['api_token_vault_path'].
     * TLS verify OFF (homelab, self-signed chains). Flip back on for prod by
     * removing CURLOPT_SSL_VERIFY* overrides here.
     *
     * Returns array: [ ok=>bool, http=>int, json=>mixed, raw=>string, error=>string? ]
     */
    private function hubRequest(array $hub, string $method, string $path, $body = null): array {
        $url = rtrim($hub['base_url'], '/') . $path;
        $token = '';
        if (!empty($hub['api_token_vault_path'])) {
            try {
                $vault = \VaultClient::instance();
                $data  = $vault->read($hub['api_token_vault_path']);
                $token = $data['token'] ?? $data['value'] ?? '';
            } catch (\Throwable $e) { /* proceed without — hub may accept anonymous */ }
        }

        $ch = curl_init($url);
        $headers = ['Accept: application/json'];
        if ($token) $headers[] = 'Authorization: Bearer ' . $token;
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // homelab self-signed
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw  = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'http' => 0, 'error' => $err ?: 'transport failed'];
        }
        $json = json_decode($raw, true);
        $ok   = ($http >= 200 && $http < 300);
        return [
            'ok'    => $ok,
            'http'  => $http,
            'json'  => $json,
            'raw'   => $raw,
            'error' => $ok ? null : ($json['error'] ?? ($err ?: "HTTP $http")),
        ];
    }
}

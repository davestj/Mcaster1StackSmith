<?php
/**
 * /api/agent/v1/ — Agent Report API
 * Accepts push data from stacksmith-agents running on hypervisors.
 * Token-authenticated (not session-authenticated).
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . '/../../../app/inc/config.php';
require_once __DIR__ . '/../../../app/inc/traits.db.class.php';

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');

// Token auth — agents send X-Agent-Token header
$token = $_SERVER['HTTP_X_AGENT_TOKEN'] ?? '';
$serverToken = '';
$tokenFile = '/opt/stacksmith/agent-token';
if (file_exists($tokenFile)) $serverToken = trim(file_get_contents($tokenFile));

if (!$token || !$serverToken || !hash_equals($serverToken, $token)) {
    http_response_code(401);
    echo json_encode(['error' => 'invalid agent token']);
    return;
}

$action = $_GET['action'] ?? '';
$input = json_decode(file_get_contents('php://input'), true) ?? [];

switch ($action) {
    case 'report-vms':
        // Agent pushes its VM inventory
        $hostName = $input['host'] ?? '';
        $hostType = $input['type'] ?? 'kvm';
        $vms = $input['vms'] ?? [];
        if (!$hostName || !is_array($vms)) {
            echo json_encode(['error' => 'host and vms[] required']);
            return;
        }

        // Get host_id
        $host = db_row("SELECT id FROM kvm_hosts WHERE name = ?", [$hostName]);
        if (!$host) {
            echo json_encode(['error' => "host '$hostName' not found in DB"]);
            return;
        }
        $hostId = $host['id'];

        // Mark all VMs on this host as stale
        db_run("UPDATE kvm_vms SET state = 'unknown' WHERE host_id = ? AND last_seen < DATE_SUB(NOW(), INTERVAL 5 MINUTE)", [$hostId]);

        $updated = 0;
        $inserted = 0;
        foreach ($vms as $vm) {
            $name = $vm['name'] ?? '';
            $state = strtolower(str_replace(' ', '', $vm['state'] ?? 'unknown'));
            if ($state === 'shutoff') $state = 'shutoff';
            elseif ($state === 'running') $state = 'running';
            elseif ($state === 'paused') $state = 'paused';
            else $state = 'unknown';

            if (!$name) continue;

            $existing = db_row("SELECT id FROM kvm_vms WHERE host_id = ? AND name = ?", [$hostId, $name]);
            if ($existing) {
                db_run("UPDATE kvm_vms SET state = ?, last_seen = NOW(), agent_source = ? WHERE id = ?",
                    [$state, $hostName, $existing['id']]);
                $updated++;
            } else {
                db_run("INSERT INTO kvm_vms (host_id, name, state, vcpu, mem_mb, disk_gb, last_seen, agent_source) VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)",
                    [$hostId, $name, $state, (int)($vm['cpu'] ?? 2), (int)(($vm['mem_gb'] ?? 2) * 1024), 40, $hostName]);
                $inserted++;
            }
        }

        // Update host last_ping
        db_run("UPDATE kvm_hosts SET last_ping = NOW(), status = 'online' WHERE id = ?", [$hostId]);

        echo json_encode(['ok' => true, 'host' => $hostName, 'updated' => $updated, 'inserted' => $inserted, 'total' => count($vms)]);
        break;

    case 'heartbeat':
        $hostName = $input['host'] ?? '';
        if ($hostName) {
            db_run("UPDATE kvm_hosts SET last_ping = NOW(), status = 'online' WHERE name = ?", [$hostName]);
        }
        echo json_encode(['ok' => true, 'time' => date('Y-m-d H:i:s')]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'unknown action: ' . $action]);
}

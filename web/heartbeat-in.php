<?php
declare(strict_types=1);
/**
 * heartbeat-in.php — MC1Watch ingest endpoint.
 *
 * Agents POST a JSON payload here every interval. We upsert host_heartbeats,
 * append host_heartbeat_events, and recompute state.
 *
 * Auth: shared X-Agent-Token header. Same token agents use to talk to the
 * StackSmith mothership in the other direction. Stored in
 * /opt/stacksmith/etc/agent-token (or AGENT_TOKEN env), one secret per fleet.
 *
 * No PHP session — this is a machine endpoint. JSON-only.
 */

header('Content-Type: application/json');
header('X-Mc1-Endpoint: heartbeat-in');

require_once __DIR__ . '/app/inc/config.php';
require_once __DIR__ . '/app/inc/traits.db.class.php';

// ── Auth ────────────────────────────────────────────────────────────────
// Accept any of the fleet-known tokens. Mothership agent and public-fleet
// agents may carry different shared secrets; both should ingest here.
function hb_load_tokens(): array {
    $tokens = [];
    $env = trim((string)getenv('AGENT_TOKEN'));
    if ($env !== '') $tokens[] = $env;
    foreach (['/opt/stacksmith/etc/agent-token',
              '/opt/stacksmith/agent-token',
              '/opt/stacksmith/public-agent-token'] as $p) {
        if (is_readable($p)) {
            $t = trim((string)file_get_contents($p));
            if ($t !== '') $tokens[] = $t;
        }
    }
    return array_values(array_unique($tokens));
}
$expectedList = hb_load_tokens();
$provided = $_SERVER['HTTP_X_AGENT_TOKEN'] ?? '';
$ok = false;
foreach ($expectedList as $exp) {
    if (hash_equals($exp, $provided)) { $ok = true; break; }
}
if (!$ok) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'invalid_or_missing_agent_token']);
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST_required']);
    return;
}

$raw = file_get_contents('php://input') ?: '';
$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_json']);
    return;
}

$hostname = trim((string)($payload['hostname'] ?? ($_SERVER['HTTP_X_AGENT_HOSTNAME'] ?? '')));
if ($hostname === '' || strlen($hostname) > 255) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'hostname_required']);
    return;
}

$now           = date('Y-m-d H:i:s');
$primaryIp     = (string)($payload['primary_ip'] ?? '');
$agentVersion  = (string)($payload['agent_version'] ?? '');
$agentPlatform = (string)($payload['agent_platform'] ?? '');
$intervalSec   = (int)($payload['interval_sec'] ?? 60);
if ($intervalSec < 5 || $intervalSec > 86400) $intervalSec = 60;
$bootTime      = '';
if (!empty($payload['boot_time'])) {
    $ts = strtotime((string)$payload['boot_time']);
    if ($ts) $bootTime = date('Y-m-d H:i:s', $ts);
}

// Sane miss windows derived from advertised cadence (host can override later via UI).
$missWarn = max(180, $intervalSec * 3);
$missCrit = max(600, $intervalSec * 10);

try {
    $db = ss_db();

    // Determine prior state so we can flag recovery.
    $prior = db_row(
        "SELECT state, last_alert_state FROM host_heartbeats WHERE hostname = ?",
        [$hostname]
    );

    // Upsert. Preserve admin-configured pause + per-host miss windows if already set.
    $sql = "
        INSERT INTO host_heartbeats
            (hostname, last_seen_at, first_seen_at, primary_ip, agent_version,
             agent_platform, boot_time, expected_every_sec, miss_warn_sec, miss_crit_sec,
             last_payload_json, state)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'ok')
        ON DUPLICATE KEY UPDATE
            last_seen_at      = VALUES(last_seen_at),
            primary_ip        = VALUES(primary_ip),
            agent_version     = VALUES(agent_version),
            agent_platform    = VALUES(agent_platform),
            boot_time         = COALESCE(VALUES(boot_time), boot_time),
            expected_every_sec= VALUES(expected_every_sec),
            last_payload_json = VALUES(last_payload_json),
            state             = IF(is_paused = 1, 'paused', 'ok')
    ";
    db_run($sql, [
        $hostname, $now, $now, $primaryIp, $agentVersion, $agentPlatform,
        $bootTime ?: null, $intervalSec, $missWarn, $missCrit,
        substr($raw, 0, 65000),
    ]);

    // Append event row (best-effort metrics).
    db_run(
        "INSERT INTO host_heartbeat_events
            (hostname, seen_at, primary_ip, sample_load, sample_ram_pct, sample_disk_pct, uptime_sec, raw_payload)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
        [
            $hostname, $now, $primaryIp,
            isset($payload['sample_load_1m']) ? (float)$payload['sample_load_1m'] : null,
            isset($payload['sample_ram_pct'])  ? (float)$payload['sample_ram_pct']  : null,
            isset($payload['sample_disk_pct']) ? (float)$payload['sample_disk_pct'] : null,
            isset($payload['agent_uptime_sec']) ? (int)$payload['agent_uptime_sec']  : null,
            substr($raw, 0, 65000),
        ]
    );

    // Recovery — log if we just came back from warn/crit and clear last_alert_state.
    if ($prior && in_array($prior['last_alert_state'], ['warn','crit'], true)) {
        db_run(
            "UPDATE host_heartbeats SET last_alert_state = 'ok', last_alert_at = NOW() WHERE hostname = ?",
            [$hostname]
        );
        db_run(
            "INSERT INTO host_heartbeat_actions (hostname, action, from_state, to_state, detail)
             VALUES (?, 'recovered', ?, 'ok', ?)",
            [$hostname, $prior['last_alert_state'], 'agent reachable again']
        );
        // Send a single recovery email so we know it cleared.
        require_once __DIR__ . '/app/inc/heartbeat-mail.php';
        ss_heartbeat_send_recovery($hostname, $prior['last_alert_state']);
    }

    echo json_encode([
        'ok' => true,
        'hostname' => $hostname,
        'recorded_at' => $now,
        'next_expected_within_sec' => $missWarn,
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'db_error', 'detail' => $e->getMessage()]);
}

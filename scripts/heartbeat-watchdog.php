<?php
declare(strict_types=1);
/**
 * heartbeat-watchdog.php — fires every ~30s via cron / systemd timer.
 *
 * Walks host_heartbeats and:
 *   - flips state to warn / crit when last_seen_at older than threshold
 *   - emails dstjohn (both addresses) on state escalation
 *   - logs every transition to host_heartbeat_actions
 *   - skips paused hosts entirely
 *
 * Usage:
 *   php scripts/heartbeat-watchdog.php   (one tick)
 *
 * Crontab:
 *   * * * * * php /opt/stacksmith/web/scripts/heartbeat-watchdog.php
 *   * * * * * sleep 30 && php /opt/stacksmith/web/scripts/heartbeat-watchdog.php
 */

$root = dirname(__DIR__);
require_once $root . '/web/app/inc/config.php';
require_once $root . '/web/app/inc/traits.db.class.php';
require_once $root . '/web/app/inc/heartbeat-mail.php';

$now      = time();
$nowSql   = date('Y-m-d H:i:s', $now);

$rows = db_rows("SELECT * FROM host_heartbeats WHERE is_paused = 0");
if (!$rows) {
    fwrite(STDOUT, "[hbwd] no hosts to check at $nowSql\n");
    return;
}

foreach ($rows as $h) {
    $hostname = (string)$h['hostname'];
    $lastAt   = strtotime((string)$h['last_seen_at']);
    if (!$lastAt) continue;
    $age = $now - $lastAt;

    $missWarn = (int)$h['miss_warn_sec'];
    $missCrit = (int)$h['miss_crit_sec'];

    $newState = 'ok';
    if ($age >= $missCrit)      $newState = 'crit';
    elseif ($age >= $missWarn)  $newState = 'warn';

    $oldState = (string)$h['state'];
    $oldAlert = (string)$h['last_alert_state'];

    // Always sync the state column so the dashboard is fresh.
    if ($newState !== $oldState) {
        db_run(
            "UPDATE host_heartbeats SET state = ? WHERE hostname = ?",
            [$newState, $hostname]
        );
        db_run(
            "INSERT INTO host_heartbeat_actions
                (hostname, action, from_state, to_state, detail)
             VALUES (?, 'state_change', ?, ?, ?)",
            [$hostname, $oldState, $newState, "age={$age}s warn={$missWarn} crit={$missCrit}"]
        );
    }

    // Alert ladder — email only on UPWARD escalation, never every tick.
    // ok -> warn  : email warn
    // warn -> crit: email crit
    // ok -> crit  : email crit (skip warn since we already crossed it)
    $shouldEmail = false;
    if ($newState === 'warn' && $oldAlert === 'ok')   $shouldEmail = true;
    if ($newState === 'crit' && $oldAlert !== 'crit') $shouldEmail = true;

    if (!$shouldEmail) continue;

    $detail = [
        'silent_for_sec'    => $age,
        'primary_ip'        => (string)($h['primary_ip'] ?? ''),
        'last_seen_at'      => (string)$h['last_seen_at'],
        'boot_time'         => (string)($h['boot_time'] ?? ''),
        'expected_every_sec'=> (int)$h['expected_every_sec'],
    ];
    [$ok, $info] = ss_heartbeat_send($hostname, $newState, $oldAlert, $detail);

    db_run(
        "UPDATE host_heartbeats
            SET last_alert_state = ?, last_alert_at = ?
          WHERE hostname = ?",
        [$newState, $nowSql, $hostname]
    );
    db_run(
        "INSERT INTO host_heartbeat_actions
            (hostname, action, from_state, to_state, detail)
         VALUES (?, ?, ?, ?, ?)",
        [$hostname, $ok ? 'alert_sent' : 'alert_failed', $oldAlert, $newState, $info]
    );

    fwrite(STDOUT,
        sprintf("[hbwd] %s: %s->%s after %ds (%s) — %s\n",
            $hostname, $oldAlert, $newState, $age, $ok ? 'sent' : 'FAILED', $info));
}

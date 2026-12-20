#!/usr/bin/env php
<?php
/**
 * ss-peers-puller — periodic federation pull.
 *
 * Iterates ss_peers rows where is_active=1 and the puller is overdue
 * (now > last_seen_at + poll_interval_s) and calls SsPeersApi::pullFromPeer()
 * for each. Result is written into ss_peer_cluster_cache + ss_peer_pull_log.
 *
 * Run via systemd timer: installer/stacksmith-ss-peers.timer (every 1 minute,
 * with per-peer poll_interval_s gate so we don't actually hit each peer that
 * often). Manual run: sudo -u www-data php scripts/ss-peers-puller.php
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
require_once $root . '/web/app/inc/config.php';
require_once $root . '/web/app/inc/traits.db.class.php';
require_once $root . '/web/app/inc/api/ApiBase.class.php';
require_once $root . '/web/app/inc/api/SsPeersApi.class.php';

$now      = time();
$peers    = db_rows("SELECT * FROM ss_peers WHERE is_active=1");
$pulled   = 0;
$skipped  = 0;
$failed   = 0;

foreach ($peers as $peer) {
    $interval = max(60, (int)($peer['poll_interval_s'] ?? 300));
    $lastSeen = $peer['last_seen_at'] ? strtotime($peer['last_seen_at']) : 0;
    if ($lastSeen && ($now - $lastSeen) < $interval) {
        $skipped++;
        continue;
    }

    fwrite(STDERR, "[ss-peers-puller] pulling " . $peer['name'] . " ...\n");
    $result = SsPeersApi::pullFromPeer($peer);
    if ($result['ok']) {
        $pulled++;
        fwrite(STDERR, sprintf(
            "  ok: %d row(s) seen / %d changed in %dms\n",
            $result['rows_seen'] ?? 0, $result['rows_changed'] ?? 0, $result['duration_ms'] ?? 0
        ));
    } else {
        $failed++;
        fwrite(STDERR, sprintf(
            "  FAIL [%s]: %s\n",
            $result['status'] ?? 'error', $result['error'] ?? '?'
        ));
    }
}

fwrite(STDERR, sprintf(
    "[ss-peers-puller] done — %d pulled, %d skipped (within poll_interval_s), %d failed\n",
    $pulled, $skipped, $failed
));
exit($failed > 0 ? 1 : 0);

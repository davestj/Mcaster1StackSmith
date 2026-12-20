#!/usr/bin/env php
<?php
/**
 * k8s-prober — periodically probe every active k8s_clusters row.
 * Re-uses K8sApi::probeCluster() so the manual Test button and the timer share code.
 *
 * Run via systemd timer: installer/stacksmith-k8-prober.timer (every 5 minutes).
 * Run manually: sudo -u www-data php scripts/k8s-prober.php
 */

declare(strict_types=1);

// Locate the StackSmith install. When invoked from /opt/stacksmith/scripts/ this resolves
// to /opt/stacksmith/web/app/inc; from the repo it resolves to web/app/inc.
$root = realpath(__DIR__ . '/..');
require_once $root . '/web/app/inc/config.php';
require_once $root . '/web/app/inc/traits.db.class.php';
require_once $root . '/web/app/inc/api/ApiBase.class.php';
require_once $root . '/web/app/inc/api/K8sApi.class.php';

$rows = db_rows("SELECT * FROM k8s_clusters WHERE is_active=1");
$total = count($rows);
$ok = 0; $bad = 0;

fwrite(STDERR, sprintf("[%s] k8s-prober: %d active cluster(s)\n", date('c'), $total));

foreach ($rows as $row) {
    $r = K8sApi::probeCluster($row, 'timer');
    $line = sprintf("  %-20s status=%-12s rtt=%4dms nodes=%s/%s ver=%s",
        $row['name'], $r['status'], $r['rtt_ms'],
        $r['nodes_ready'] ?? '?', $r['nodes_total'] ?? '?',
        $r['server_version'] ?? '?');
    if ($r['ok']) { $ok++; fwrite(STDOUT, $line . "\n"); }
    else          { $bad++; fwrite(STDERR, $line . "  msg=" . substr((string)$r['message'], 0, 120) . "\n"); }
}

fwrite(STDERR, sprintf("[%s] k8s-prober done: ok=%d bad=%d\n", date('c'), $ok, $bad));
exit($bad > 0 && $ok === 0 ? 1 : 0);

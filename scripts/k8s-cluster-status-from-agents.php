#!/usr/bin/env php
<?php
/**
 * k8s-cluster-status-from-agents — derive cluster status from k8s-agent
 * heartbeats and write the result back into k8s_clusters.
 *
 * Why: kube-API at 10.10.10.X:6443 is private + only reachable from inside
 * each cluster's libvirt network. From StackSmith's perspective (.com or
 * .local) we cannot directly probe https://10.10.10.91:6443. But we DO have
 * agents in each pod (DaemonSet) that POST heartbeats to /api/k8s-agent/v1/.
 * So we synthesize last_status / nodes_total / nodes_ready from those rows
 * instead of from a kube-api round trip.
 *
 * Run via systemd timer every 60s on .com.
 * For .local, the federation puller copies the resulting columns over.
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
require_once $root . '/web/app/inc/config.php';
require_once $root . '/web/app/inc/traits.db.class.php';

// Window: an agent that hasn't heartbeated in this many seconds is stale.
const STALE_AFTER_SEC = 120;
// Min agents required to call cluster "ok" — 1 heartbeating agent is enough
// to call the cluster reachable.
const MIN_AGENTS_OK   = 1;

$clusters = db_rows("SELECT id, name, environment FROM k8s_clusters
                     WHERE environment='public_cloud' AND is_active=1");

$updated = 0;
foreach ($clusters as $c) {
    // Live agent count (last_seen within window)
    $row = db_row("SELECT
                       COUNT(*) AS total,
                       SUM(CASE WHEN last_seen > DATE_SUB(NOW(), INTERVAL ? SECOND) THEN 1 ELSE 0 END) AS live,
                       MAX(last_seen) AS most_recent,
                       MAX(agent_version) AS version
                   FROM k8s_cluster_agents WHERE cluster_id=?",
                  [STALE_AFTER_SEC, $c['id']]);

    $total = (int)($row['total'] ?? 0);
    $live  = (int)($row['live']  ?? 0);

    // Most-recent heartbeat row gives us nodes_total + nodes_ready as last
    // observed inside the cluster.
    $hb = db_row("SELECT nodes_total, nodes_ready, received_at
                  FROM k8s_agent_heartbeat_log
                  WHERE cluster_id=? AND received_at > DATE_SUB(NOW(), INTERVAL ? SECOND)
                  ORDER BY received_at DESC LIMIT 1",
                 [$c['id'], STALE_AFTER_SEC]);

    if ($live >= MIN_AGENTS_OK) {
        $status = 'ok';
        $msg    = sprintf('%d/%d agent(s) live, last_heartbeat=%s', $live, $total, $row['most_recent']);
    } elseif ($total > 0) {
        $status = 'unreachable';
        $msg    = sprintf('%d agent(s) registered but none heartbeated in %ds', $total, STALE_AFTER_SEC);
    } else {
        $status = 'unreachable';
        $msg    = 'no agents registered';
    }

    db_run("UPDATE k8s_clusters
            SET last_status=?, last_status_msg=?, last_health_at=NOW(),
                nodes_total=?, nodes_ready=?, server_version=COALESCE(?, server_version)
            WHERE id=?",
           [
               $status,
               $msg,
               $hb['nodes_total'] ?? null,
               $hb['nodes_ready'] ?? null,
               $row['version'] ?? null,
               $c['id'],
           ]);

    db_run("INSERT INTO k8s_cluster_health_log
            (cluster_id, status, nodes_total, nodes_ready, message, source)
            VALUES (?, ?, ?, ?, ?, 'agent-aggregate')",
           [$c['id'], $status, $hb['nodes_total'] ?? null, $hb['nodes_ready'] ?? null, $msg]);

    $updated++;
    fwrite(STDERR, sprintf("[k8s-status] cluster=%s status=%s %s\n", $c['name'], $status, $msg));
}

fwrite(STDERR, "[k8s-status] done — $updated cluster(s) updated\n");
exit(0);

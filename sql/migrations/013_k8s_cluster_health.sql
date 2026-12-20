-- 013_k8s_cluster_health.sql
-- Adds live-health columns + per-probe history for k8s_clusters.
-- Driven by K8sApi::testCluster (manual click) AND scripts/k8s-prober.php (timer).

ALTER TABLE k8s_clusters
    ADD COLUMN IF NOT EXISTS last_status      VARCHAR(16)  DEFAULT NULL AFTER last_ping,
    ADD COLUMN IF NOT EXISTS last_status_msg  TEXT         DEFAULT NULL AFTER last_status,
    ADD COLUMN IF NOT EXISTS last_health_at   DATETIME     DEFAULT NULL AFTER last_status_msg,
    ADD COLUMN IF NOT EXISTS server_version   VARCHAR(32)  DEFAULT NULL AFTER last_health_at,
    ADD COLUMN IF NOT EXISTS nodes_total      INT UNSIGNED DEFAULT NULL AFTER server_version,
    ADD COLUMN IF NOT EXISTS nodes_ready      INT UNSIGNED DEFAULT NULL AFTER nodes_total;

CREATE TABLE IF NOT EXISTS k8s_cluster_health_log (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id    INT UNSIGNED NOT NULL,
    probed_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status        VARCHAR(16) NOT NULL,           -- ok | unreachable | auth_failed | timeout | error
    rtt_ms        INT UNSIGNED DEFAULT NULL,
    server_version VARCHAR(32) DEFAULT NULL,
    nodes_total   INT UNSIGNED DEFAULT NULL,
    nodes_ready   INT UNSIGNED DEFAULT NULL,
    message       TEXT DEFAULT NULL,
    source        VARCHAR(16) NOT NULL DEFAULT 'manual',  -- manual | timer | agent
    KEY idx_kchl_cluster (cluster_id, probed_at),
    KEY idx_kchl_recent  (probed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

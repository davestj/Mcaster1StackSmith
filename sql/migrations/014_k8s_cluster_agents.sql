-- 014_k8s_cluster_agents.sql
-- Phase C: stacksmith-k8-agent registration + heartbeat tracking.
-- One row per agent pod (DaemonSet => one per node).

CREATE TABLE IF NOT EXISTS k8s_cluster_agents (
    id                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id            INT UNSIGNED NOT NULL,
    agent_id              VARCHAR(96)  NOT NULL,             -- node_name + cluster_id
    node_name             VARCHAR(96)  NOT NULL,
    endpoint_url          VARCHAR(255) DEFAULT NULL,         -- https://<node>:31430 — pull endpoint
    bootstrap_token_hash  CHAR(64)     DEFAULT NULL,         -- one-time token at register
    long_token_hash       CHAR(64)     DEFAULT NULL,         -- long-lived heartbeat token (rotated)
    public_cert_pem       TEXT         DEFAULT NULL,         -- agent's TLS cert for mTLS pin
    agent_version         VARCHAR(32)  DEFAULT NULL,
    prometheus_present    TINYINT(1)   DEFAULT 0,
    prometheus_endpoint   VARCHAR(255) DEFAULT NULL,
    nodes_total           INT UNSIGNED DEFAULT NULL,
    nodes_ready           INT UNSIGNED DEFAULT NULL,
    uptime_secs           INT UNSIGNED DEFAULT NULL,
    last_seen             DATETIME     DEFAULT NULL,
    registered_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_kca_cluster_agent (cluster_id, agent_id),
    KEY idx_kca_last_seen (last_seen),
    KEY idx_kca_cluster   (cluster_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Audit/log per heartbeat — bounded by retention prune (TODO: add to event_scheduler).
CREATE TABLE IF NOT EXISTS k8s_agent_heartbeat_log (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id   INT UNSIGNED NOT NULL,
    agent_id     VARCHAR(96)  NOT NULL,
    received_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    nodes_total  INT UNSIGNED DEFAULT NULL,
    nodes_ready  INT UNSIGNED DEFAULT NULL,
    uptime_secs  INT UNSIGNED DEFAULT NULL,
    KEY idx_kahl_recent (received_at),
    KEY idx_kahl_cluster_agent (cluster_id, agent_id, received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

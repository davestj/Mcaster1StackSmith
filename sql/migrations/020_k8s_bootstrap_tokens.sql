-- 020_k8s_bootstrap_tokens.sql
-- Per-cluster bootstrap tokens used by stacksmith-k8-agent on first registration.
-- The token is single-use (consumed on agent_register) and embedded in the
-- DaemonSet's ConfigMap at install-time via the "Issue install command" flow.

CREATE TABLE IF NOT EXISTS k8s_bootstrap_tokens (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    token_prefix    VARCHAR(16)  NOT NULL,                    -- first 8 hex chars (lookup index)
    token_hash      VARCHAR(255) NOT NULL,                    -- bcrypt of the random token
    expires_at      DATETIME     NOT NULL,
    consumed_at     DATETIME     DEFAULT NULL,
    consumed_by_ip  VARCHAR(64)  DEFAULT NULL,
    note            VARCHAR(255) DEFAULT NULL,
    created_by      INT UNSIGNED DEFAULT NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_kbt_prefix  (token_prefix),
    KEY idx_kbt_cluster (cluster_id, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

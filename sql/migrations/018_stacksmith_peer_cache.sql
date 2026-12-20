-- 018_stacksmith_peer_cache.sql
-- Federation read-only cache. Whatever ss-peers-puller pulls from a peer's
-- REST API gets upserted here so the local UI can render it without re-fetching
-- on every page load. Composite key (peer_id, remote_id) — peer's row IDs are
-- per-instance and we never collapse them under our own ID space.

CREATE TABLE IF NOT EXISTS ss_peer_cluster_cache (
    peer_id         INT UNSIGNED NOT NULL,
    remote_id       INT UNSIGNED NOT NULL,
    name            VARCHAR(100) NOT NULL,
    environment     VARCHAR(16)  NOT NULL,
    region          VARCHAR(16)  DEFAULT NULL,
    libvirt_host    VARCHAR(96)  DEFAULT NULL,
    api_server_url  VARCHAR(500) DEFAULT NULL,
    is_active       TINYINT(1)   DEFAULT NULL,
    last_status     VARCHAR(16)  DEFAULT NULL,
    server_version  VARCHAR(32)  DEFAULT NULL,
    nodes_total     INT UNSIGNED DEFAULT NULL,
    nodes_ready     INT UNSIGNED DEFAULT NULL,
    service_links   LONGTEXT     DEFAULT NULL,              -- JSON copied verbatim
    raw_json        LONGTEXT     DEFAULT NULL,              -- full peer row for debugging
    fetched_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (peer_id, remote_id),
    KEY idx_peer (peer_id),
    KEY idx_env  (environment)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ss_peer_pull_log (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    peer_id         INT UNSIGNED NOT NULL,
    pulled_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    duration_ms     INT UNSIGNED DEFAULT NULL,
    rows_seen       INT UNSIGNED DEFAULT NULL,
    rows_changed    INT UNSIGNED DEFAULT NULL,
    status          VARCHAR(16) NOT NULL,                   -- ok|unreachable|auth_failed|timeout|error
    message         TEXT DEFAULT NULL,
    KEY idx_peer_pulled (peer_id, pulled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 011_host_heartbeats.sql — heartbeat ingest table for MC1Watch Phase 0.5.
-- Each agent posts /api/v1/heartbeats/in every N seconds. Watchdog cron flags
-- hosts whose last_seen_at is older than miss_warn_sec / miss_crit_sec.
-- No FK constraints (project rule).

CREATE TABLE IF NOT EXISTS host_heartbeats (
    hostname            VARCHAR(255) NOT NULL,
    last_seen_at        DATETIME NOT NULL,
    first_seen_at       DATETIME NOT NULL,
    primary_ip          VARCHAR(64),
    agent_version       VARCHAR(64),
    agent_platform      VARCHAR(32),
    boot_time           DATETIME,
    expected_every_sec  INT UNSIGNED NOT NULL DEFAULT 60,
    miss_warn_sec       INT UNSIGNED NOT NULL DEFAULT 180,
    miss_crit_sec       INT UNSIGNED NOT NULL DEFAULT 600,
    is_paused           TINYINT(1) NOT NULL DEFAULT 0,
    pause_reason        VARCHAR(255),
    last_payload_json   MEDIUMTEXT,
    state               ENUM('ok','warn','crit','paused','unknown') NOT NULL DEFAULT 'unknown',
    last_alert_state    ENUM('ok','warn','crit') NOT NULL DEFAULT 'ok',
    last_alert_at       DATETIME,
    notes               TEXT,
    PRIMARY KEY (hostname),
    INDEX idx_state (state),
    INDEX idx_last_seen (last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only event log (every ingest writes one row; useful for forensics).
CREATE TABLE IF NOT EXISTS host_heartbeat_events (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    hostname        VARCHAR(255) NOT NULL,
    seen_at         DATETIME NOT NULL,
    primary_ip      VARCHAR(64),
    sample_load     DOUBLE,
    sample_ram_pct  DOUBLE,
    sample_disk_pct DOUBLE,
    uptime_sec      BIGINT UNSIGNED,
    raw_payload     TEXT,
    INDEX idx_host_time (hostname, seen_at),
    INDEX idx_seen (seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Watchdog action log — every state transition + every email sent.
CREATE TABLE IF NOT EXISTS host_heartbeat_actions (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    hostname        VARCHAR(255) NOT NULL,
    action          ENUM('state_change','alert_sent','alert_failed','recovered','paused','resumed','manual_resolve') NOT NULL,
    from_state      VARCHAR(16),
    to_state        VARCHAR(16),
    detail          TEXT,
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_host (hostname),
    INDEX idx_action (action),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- PODAF — Pod Application Firewall (Dave St. John coinage)
--
-- Distributed mc1bd-agent fleet + policy + event registry for StackSmith UI.
-- Mirrors the hub-side backdraft_agents table (in mcaster1_backdraft DB) for
-- fast local queries, cross-cluster rollups, and audit. Hub remains source
-- of truth; StackSmith syncs from the hub via /agent/v1/agents.
-- ============================================================================

CREATE TABLE IF NOT EXISTS podaf_agents (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    agent_id           VARCHAR(64)   NOT NULL,
    hub_endpoint       VARCHAR(255)  NOT NULL DEFAULT '',   -- which BackDraft hub this agent reports to
    hostname           VARCHAR(255)  NOT NULL DEFAULT '',
    mode               ENUM('shipper','waf','podaf') NOT NULL DEFAULT 'shipper',
    version            VARCHAR(32)   NOT NULL DEFAULT '',
    os                 VARCHAR(64)   NOT NULL DEFAULT '',
    arch               VARCHAR(16)   NOT NULL DEFAULT '',
    cluster            VARCHAR(128)  NOT NULL DEFAULT '',
    namespace          VARCHAR(128)  NOT NULL DEFAULT '',
    pod                VARCHAR(255)  NOT NULL DEFAULT '',
    node               VARCHAR(255)  NOT NULL DEFAULT '',
    labels_json        TEXT          NULL,
    cert_fingerprint   VARCHAR(128)  NOT NULL DEFAULT '',
    cert_issuer        VARCHAR(256)  NOT NULL DEFAULT '',
    cert_not_after     DATETIME      NULL,
    enrolled_at        DATETIME      NULL,
    last_seen_at       DATETIME      NULL,
    events_ingested    BIGINT UNSIGNED NOT NULL DEFAULT 0,
    threats_ingested   BIGINT UNSIGNED NOT NULL DEFAULT 0,
    rules_rev_applied  INT UNSIGNED  NOT NULL DEFAULT 0,
    status             ENUM('pending','active','stale','disabled','revoked') NOT NULL DEFAULT 'pending',
    notes              TEXT          NULL,
    created_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_podaf_agent_id (agent_id),
    KEY idx_podaf_hub (hub_endpoint),
    KEY idx_podaf_status (status),
    KEY idx_podaf_last_seen (last_seen_at),
    KEY idx_podaf_cluster_ns (cluster, namespace)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Policy bundles pushed to agents (rule sets, threshold, blacklists, action).
CREATE TABLE IF NOT EXISTS podaf_policies (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100)  NOT NULL,
    description     TEXT          NULL,
    scope_type      ENUM('global','cluster','namespace','agent','mode') NOT NULL DEFAULT 'global',
    scope_value     VARCHAR(255)  NOT NULL DEFAULT '',
    waf_mode        ENUM('learning','active','disabled') NOT NULL DEFAULT 'learning',
    threat_threshold TINYINT UNSIGNED NOT NULL DEFAULT 75,
    rules_json      LONGTEXT      NULL,
    blacklist_json  LONGTEXT      NULL,
    revision        INT UNSIGNED  NOT NULL DEFAULT 1,
    enabled         TINYINT(1)    NOT NULL DEFAULT 1,
    created_by      INT UNSIGNED  NULL,
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_podaf_policy_name (name),
    KEY idx_podaf_scope (scope_type, scope_value),
    KEY idx_podaf_enabled (enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Realtime WAF events ingested from agents (high-volume — partition/prune offline).
CREATE TABLE IF NOT EXISTS podaf_events (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    agent_id        VARCHAR(64)   NOT NULL,
    occurred_at     DATETIME(3)   NOT NULL,
    received_at     DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    site            VARCHAR(255)  NOT NULL DEFAULT '',
    src_ip          VARCHAR(45)   NOT NULL DEFAULT '',
    method          VARCHAR(10)   NOT NULL DEFAULT '',
    path            VARCHAR(2048) NOT NULL DEFAULT '',
    user_agent      VARCHAR(1024) NOT NULL DEFAULT '',
    status          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    response_bytes  INT UNSIGNED  NOT NULL DEFAULT 0,
    matched_rules   VARCHAR(512)  NOT NULL DEFAULT '',
    score           TINYINT UNSIGNED NOT NULL DEFAULT 0,
    action_taken    ENUM('pass','log','flag','block','challenge') NOT NULL DEFAULT 'pass',
    KEY idx_podaf_evt_agent (agent_id, occurred_at),
    KEY idx_podaf_evt_time (occurred_at),
    KEY idx_podaf_evt_src (src_ip),
    KEY idx_podaf_evt_action (action_taken),
    KEY idx_podaf_evt_score (score)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Registered BackDraft hubs (one per deployment — e.g. mc1desktop + backdraft-mc1ks).
CREATE TABLE IF NOT EXISTS podaf_hubs (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100)  NOT NULL,
    base_url        VARCHAR(255)  NOT NULL,              -- e.g. https://backdraft.mcaster1.local:8832
    environment     VARCHAR(32)   NOT NULL DEFAULT 'homelab',
    api_token_vault_path VARCHAR(200) NULL,              -- Vault path for hub API bearer token
    enrollment_token_vault_path VARCHAR(200) NULL,       -- Vault path for fresh-agent enrollment
    ca_cert_path    VARCHAR(300)  NULL,
    last_synced_at  DATETIME      NULL,
    last_sync_status ENUM('ok','error','pending') NOT NULL DEFAULT 'pending',
    last_sync_error TEXT          NULL,
    enabled         TINYINT(1)    NOT NULL DEFAULT 1,
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_podaf_hub_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Seed the two known hubs built in this session.
INSERT IGNORE INTO podaf_hubs (name, base_url, environment, enabled) VALUES
    ('mc1desktop',      'https://backdraft.mcaster1.local:8832',      'homelab',  1),
    ('backdraft-mc1ks', 'https://backdraft-mc1ks.mcaster1.local:8832', 'homelab',  1);

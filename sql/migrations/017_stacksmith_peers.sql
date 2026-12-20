-- 017_stacksmith_peers.sql
-- Adds the federation-peer registry. Same migration runs on every StackSmith
-- instance — both .local (homelab) and .com (public). Symmetric peering.
--
-- Each row points at another StackSmith we can pull cluster/agent state from
-- via its REST API using a bearer token issued by that peer.

CREATE TABLE IF NOT EXISTS ss_peers (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(96)  NOT NULL,                  -- e.g. "stacksmith.mcaster1.com"
    base_url        VARCHAR(255) NOT NULL,                  -- "https://stacksmith.mcaster1.com"
    bearer_token    VARCHAR(255) DEFAULT NULL,              -- read-only token issued by the peer
    ca_bundle_path  VARCHAR(255) DEFAULT NULL,              -- optional CA pin
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    last_status     VARCHAR(16)  DEFAULT NULL,              -- ok|unreachable|auth_failed|timeout
    last_seen_at    DATETIME     DEFAULT NULL,
    last_error      TEXT         DEFAULT NULL,
    poll_interval_s INT UNSIGNED NOT NULL DEFAULT 300,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ss_peers_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

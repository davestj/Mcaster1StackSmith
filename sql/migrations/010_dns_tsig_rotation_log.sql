-- =====================================================================
-- 010_dns_tsig_rotation_log.sql
-- Audit trail for TSIG key rotations driven by bind-tsig-keys.php.
-- Mcaster1StackSmith — DevSecOps Container & Infrastructure Management
-- NO foreign-key constraints (project rule).
--
-- The rotation flow on a primary BIND host:
--   1. UI calls /dns/tsig/usage to enumerate zones + secondaries.
--   2. Operator confirms, UI calls /dns/tsig/rotate (atomic local swap).
--   3. UI fans out new key body to each secondary's /dns/tsig/install-key.
--   4. UI verifies via a test AXFR.
--
-- Each step lands a row in this table — but NEVER the key bytes. We only
-- store metadata: zones touched, IPs notified, return codes, and the
-- detail JSON which is sanitised by the rotate flow before insertion.
-- =====================================================================

USE mcaster1_stacksmith;

CREATE TABLE IF NOT EXISTS dns_tsig_rotation_log (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    key_name        VARCHAR(64)   NOT NULL,
    actor_user_id   INT UNSIGNED  DEFAULT NULL,

    started_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at     DATETIME      DEFAULT NULL,
    status          ENUM('started','succeeded','failed','rolled_back')
                        NOT NULL DEFAULT 'started',
    step            VARCHAR(40)   NOT NULL DEFAULT 'init',

    -- Detail JSON columns deliberately do NOT include any key body / secret.
    -- The rotate flow strips `new_key_body` from the response before logging.
    detail_json     JSON          DEFAULT NULL,

    -- Counts kept on the row for quick filtering without parsing the JSON.
    zones_count        INT UNSIGNED NOT NULL DEFAULT 0,
    secondaries_count  INT UNSIGNED NOT NULL DEFAULT 0,
    secondaries_ok     INT UNSIGNED NOT NULL DEFAULT 0,
    secondaries_failed INT UNSIGNED NOT NULL DEFAULT 0,

    KEY idx_key_name (key_name),
    KEY idx_status_time (status, started_at),
    KEY idx_step_time (step, started_at)
) ENGINE=InnoDB;

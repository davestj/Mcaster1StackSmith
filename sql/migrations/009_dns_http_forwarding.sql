-- =====================================================================
-- 009_dns_http_forwarding.sql
-- GoDaddy-style HTTP redirect rules attached to BIND zones.
-- Mcaster1StackSmith — DevSecOps Container & Infrastructure Management
-- NO foreign-key constraints (project rule).
-- =====================================================================

USE mcaster1_stacksmith;

-- ---------------------------------------------------------------------
-- dns_http_forwarding
-- One row per <subdomain>.<zone> redirect rule. The redirect server is
-- always the us-west host (15.204.91.208). nginx vhost lives at
-- /etc/nginx/sites-enabled/forward-<zone>.conf and bundles all rules for
-- the zone. forward_type drives whether nginx returns 301, 302, or
-- serves a masking iframe page.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS dns_http_forwarding (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    zone            VARCHAR(253)  NOT NULL,
    subdomain       VARCHAR(253)  NOT NULL DEFAULT '@',
    fqdn            VARCHAR(253)  NOT NULL,

    scheme          ENUM('http','https') NOT NULL DEFAULT 'https',
    destination_url VARCHAR(2048) NOT NULL,
    forward_type    ENUM('permanent','temporary','masked') NOT NULL DEFAULT 'permanent',

    -- Bookkeeping for the side-effects this rule owns. Cleanup uses these
    -- to know what to remove on delete.
    a_record_target VARCHAR(45)   NOT NULL DEFAULT '15.204.91.208',
    a_record_added  TINYINT(1)    NOT NULL DEFAULT 0,
    nginx_vhost_path VARCHAR(255) DEFAULT NULL,
    le_cert_name    VARCHAR(253)  DEFAULT NULL,
    le_cert_issued  TINYINT(1)    NOT NULL DEFAULT 0,

    status          ENUM('pending','active','error','disabled') NOT NULL DEFAULT 'pending',
    last_error      TEXT DEFAULT NULL,

    created_by      INT UNSIGNED  DEFAULT NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_fqdn (fqdn),
    KEY idx_zone (zone),
    KEY idx_status (status)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- dns_http_forwarding_audit
-- Row-level audit trail. Every create / update / delete / nginx-reload
-- attempt lands here so we can debug a broken redirect without scraping
-- syslog. The forwarding feature does NOT touch DKIM keys (per the
-- never-regenerate-DKIM policy).
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS dns_http_forwarding_audit (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rule_id         INT UNSIGNED  DEFAULT NULL,
    fqdn            VARCHAR(253)  DEFAULT NULL,
    actor_user_id   INT UNSIGNED  DEFAULT NULL,
    action          VARCHAR(40)   NOT NULL,
    detail          TEXT          DEFAULT NULL,
    success         TINYINT(1)    NOT NULL DEFAULT 1,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rule (rule_id),
    KEY idx_fqdn (fqdn),
    KEY idx_action_time (action, created_at)
) ENGINE=InnoDB;

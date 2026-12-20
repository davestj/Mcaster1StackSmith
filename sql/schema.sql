-- Mcaster1StackSmith — Database Schema
-- DevSecOps Container & Infrastructure Management Platform
-- Celenite Stack Architecture
-- NO FOREIGN KEY CONSTRAINTS

CREATE DATABASE IF NOT EXISTS mcaster1_stacksmith
    CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE mcaster1_stacksmith;

-- ── Users & Auth ───────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS users (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username        VARCHAR(50) NOT NULL,
    email           VARCHAR(200) NOT NULL,
    password_hash   VARCHAR(255) NOT NULL,
    display_name    VARCHAR(100) DEFAULT NULL,
    role            ENUM('admin','operator','viewer') NOT NULL DEFAULT 'viewer',
    mfa_secret      VARCHAR(64) DEFAULT NULL,
    mfa_backup_codes TEXT DEFAULT NULL,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    force_password_change TINYINT(1) NOT NULL DEFAULT 1,
    last_login      DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_username (username),
    UNIQUE KEY uq_email (email)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sessions (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NOT NULL,
    token           VARCHAR(128) NOT NULL,
    ip_address      VARCHAR(45) DEFAULT NULL,
    user_agent      VARCHAR(500) DEFAULT NULL,
    expires_at      DATETIME NOT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_token (token),
    KEY idx_user (user_id),
    KEY idx_expires (expires_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_log (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED DEFAULT NULL,
    action          VARCHAR(100) NOT NULL,
    entity_type     VARCHAR(50) DEFAULT NULL,
    entity_id       VARCHAR(200) DEFAULT NULL,
    details         TEXT DEFAULT NULL,
    ip_address      VARCHAR(45) DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_user (user_id),
    KEY idx_action (action),
    KEY idx_entity (entity_type, entity_id),
    KEY idx_created (created_at)
) ENGINE=InnoDB;

-- ── Docker / Podman Hosts ──────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS docker_hosts (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100) NOT NULL,
    runtime         ENUM('docker','podman') NOT NULL DEFAULT 'docker',
    socket_path     VARCHAR(500) NOT NULL DEFAULT '/var/run/docker.sock',
    api_url         VARCHAR(500) DEFAULT NULL,
    tls_enabled     TINYINT(1) NOT NULL DEFAULT 0,
    tls_cert_credential_id INT UNSIGNED DEFAULT NULL,
    is_remote       TINYINT(1) NOT NULL DEFAULT 0,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    last_ping       DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS container_snapshots (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    host_id         INT UNSIGNED NOT NULL,
    container_id    VARCHAR(64) NOT NULL,
    name            VARCHAR(200) NOT NULL,
    image           VARCHAR(500) NOT NULL,
    state           VARCHAR(20) NOT NULL,
    status          VARCHAR(200) DEFAULT NULL,
    ports_json      TEXT DEFAULT NULL,
    labels_json     TEXT DEFAULT NULL,
    cpu_percent     FLOAT DEFAULT NULL,
    memory_usage    BIGINT UNSIGNED DEFAULT NULL,
    memory_limit    BIGINT UNSIGNED DEFAULT NULL,
    network_rx      BIGINT UNSIGNED DEFAULT NULL,
    network_tx      BIGINT UNSIGNED DEFAULT NULL,
    captured_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_host (host_id),
    KEY idx_container (container_id),
    KEY idx_captured (captured_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS compose_stacks (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(200) NOT NULL,
    host_id         INT UNSIGNED NOT NULL,
    yaml_content    MEDIUMTEXT NOT NULL,
    project_dir     VARCHAR(500) DEFAULT NULL,
    status          ENUM('deployed','stopped','error','unknown') NOT NULL DEFAULT 'unknown',
    container_count INT UNSIGNED DEFAULT 0,
    deployed_at     DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_host (host_id)
) ENGINE=InnoDB;

-- ── Image Management ───────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS image_scans (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    host_id         INT UNSIGNED DEFAULT NULL,
    image_name      VARCHAR(500) NOT NULL,
    image_tag       VARCHAR(200) NOT NULL DEFAULT 'latest',
    image_digest    VARCHAR(128) DEFAULT NULL,
    scan_tool       ENUM('trivy','grype','manual') NOT NULL DEFAULT 'trivy',
    critical_count  INT UNSIGNED NOT NULL DEFAULT 0,
    high_count      INT UNSIGNED NOT NULL DEFAULT 0,
    medium_count    INT UNSIGNED NOT NULL DEFAULT 0,
    low_count       INT UNSIGNED NOT NULL DEFAULT 0,
    vulnerabilities_json MEDIUMTEXT DEFAULT NULL,
    scanned_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_image (image_name, image_tag),
    KEY idx_scanned (scanned_at)
) ENGINE=InnoDB;

-- ── Kubernetes ─────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS k8s_clusters (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100) NOT NULL,
    context         VARCHAR(200) NOT NULL,
    api_server_url  VARCHAR(500) DEFAULT NULL,
    kubeconfig_path VARCHAR(500) DEFAULT NULL,
    auth_type       ENUM('kubeconfig','token','aws_eks','azure_aks') NOT NULL DEFAULT 'kubeconfig',
    credential_id   INT UNSIGNED DEFAULT NULL,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    last_ping       DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_context (context)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS k8s_snapshots (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    namespace       VARCHAR(100) NOT NULL DEFAULT 'default',
    resource_type   VARCHAR(50) NOT NULL,
    resource_name   VARCHAR(200) NOT NULL,
    resource_json   MEDIUMTEXT DEFAULT NULL,
    captured_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cluster (cluster_id),
    KEY idx_type (resource_type),
    KEY idx_captured (captured_at)
) ENGINE=InnoDB;

-- ── Cloud Registries ───────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS registries (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(200) NOT NULL,
    type            ENUM('ecr','acr','dockerhub','harbor','ghcr','custom') NOT NULL,
    url             VARCHAR(500) NOT NULL,
    region          VARCHAR(50) DEFAULT NULL,
    credential_id   INT UNSIGNED DEFAULT NULL,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    last_sync       DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS registry_repos (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    registry_id     INT UNSIGNED NOT NULL,
    repo_name       VARCHAR(500) NOT NULL,
    tag_count       INT UNSIGNED DEFAULT 0,
    image_count     BIGINT UNSIGNED DEFAULT 0,
    last_pushed_at  DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_registry (registry_id)
) ENGINE=InnoDB;

-- ── Credential Vault (encrypted at rest) ───────────────────────────────────

CREATE TABLE IF NOT EXISTS credentials (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(200) NOT NULL,
    type            ENUM('aws','azure','docker','k8s','smtp','twilio','custom') NOT NULL,
    description     VARCHAR(500) DEFAULT NULL,
    encrypted_data  MEDIUMBLOB NOT NULL,
    iv              VARBINARY(16) NOT NULL,
    salt            VARBINARY(32) NOT NULL,
    created_by      INT UNSIGNED DEFAULT NULL,
    rotated_at      DATETIME DEFAULT NULL,
    expires_at      DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_type (type)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS credential_access_log (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    credential_id   INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    action          ENUM('read','create','update','delete','rotate') NOT NULL,
    ip_address      VARCHAR(45) DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_credential (credential_id),
    KEY idx_user (user_id),
    KEY idx_created (created_at)
) ENGINE=InnoDB;

-- ── Alerts ─────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS alert_rules (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(200) NOT NULL,
    condition_type  ENUM('container_down','container_restart','high_cpu','high_memory','high_disk','image_vuln','cert_expiry','custom') NOT NULL,
    threshold       VARCHAR(50) DEFAULT NULL,
    target          VARCHAR(500) DEFAULT NULL,
    notify_email    VARCHAR(500) DEFAULT NULL,
    notify_sms      VARCHAR(50) DEFAULT NULL,
    cooldown_mins   INT UNSIGNED NOT NULL DEFAULT 15,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    last_fired      DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS alert_history (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rule_id         INT UNSIGNED DEFAULT NULL,
    severity        ENUM('info','warning','critical','emergency') NOT NULL DEFAULT 'warning',
    title           VARCHAR(300) NOT NULL,
    message         TEXT DEFAULT NULL,
    acknowledged_by INT UNSIGNED DEFAULT NULL,
    acknowledged_at DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rule (rule_id),
    KEY idx_severity (severity),
    KEY idx_created (created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sms_config (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    provider        ENUM('twilio','sns') NOT NULL DEFAULT 'twilio',
    credential_id   INT UNSIGNED NOT NULL,
    from_number     VARCHAR(20) DEFAULT NULL,
    is_active       TINYINT(1) NOT NULL DEFAULT 0,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ── Package Management ─────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS package_snapshots (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    host_name       VARCHAR(100) NOT NULL,
    manager         ENUM('brew','chocolatey','apt','dnf','yum') NOT NULL,
    package_name    VARCHAR(200) NOT NULL,
    version         VARCHAR(100) DEFAULT NULL,
    is_outdated     TINYINT(1) NOT NULL DEFAULT 0,
    latest_version  VARCHAR(100) DEFAULT NULL,
    captured_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_host (host_name),
    KEY idx_manager (manager),
    KEY idx_captured (captured_at)
) ENGINE=InnoDB;

-- ── Nginx Management ───────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS nginx_configs (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    host_name       VARCHAR(100) NOT NULL,
    server_name     VARCHAR(200) NOT NULL,
    config_content  MEDIUMTEXT NOT NULL,
    config_path     VARCHAR(500) NOT NULL,
    is_enabled      TINYINT(1) NOT NULL DEFAULT 1,
    ssl_enabled     TINYINT(1) NOT NULL DEFAULT 0,
    ssl_cert_path   VARCHAR(500) DEFAULT NULL,
    ssl_expiry      DATE DEFAULT NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ── Settings ───────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS settings (
    setting_key     VARCHAR(100) PRIMARY KEY,
    setting_value   TEXT DEFAULT NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ── Seed Data ──────────────────────────────────────────────────────────────

-- Default admin (password: changeme123, Argon2id placeholder — set properly on first login)
INSERT IGNORE INTO users (username, email, password_hash, display_name, role, force_password_change)
VALUES ('dstjohn', 'davestj@gmail.com', '$argon2id$v=19$m=65536,t=4,p=1$placeholder$changeme', 'Dave St. John', 'admin', 1);

-- Default Docker host (local socket)
INSERT IGNORE INTO docker_hosts (name, runtime, socket_path, is_remote, is_active)
VALUES ('localhost', 'docker', '/var/run/docker.sock', 0, 1);

-- Default settings
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
('app_name', 'Mcaster1StackSmith'),
('app_version', '0.1.0-alpha'),
('smtp_host', 'smtppro.zoho.com'),
('smtp_port', '587'),
('smtp_user', 'dstjohn@mcaster1.com'),
('smtp_from', 'info@mcaster1.com'),
('smtp_from_name', 'Mcaster1 StackSmith'),
('alert_email', 'davestj@gmail.com'),
('container_stats_interval', '30'),
('audit_retention_days', '90'),
('snapshot_retention_days', '7');

-- Default alert rules
INSERT IGNORE INTO alert_rules (name, condition_type, threshold, notify_email, is_active) VALUES
('Container Down', 'container_down', NULL, 'davestj@gmail.com', 1),
('High CPU (>90%)', 'high_cpu', '90', 'davestj@gmail.com', 1),
('High Memory (>85%)', 'high_memory', '85', 'davestj@gmail.com', 1),
('Critical Vulnerabilities', 'image_vuln', 'critical', 'davestj@gmail.com', 1);

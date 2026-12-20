-- 015_host_hardware_profile.sql
-- Hardware profile rows for any host StackSmith manages — keyed by IP so it joins
-- to either infrastructure_hosts.ip OR cloud_servers.ip without FK constraints
-- (project rule: no FK constraints).
-- Populated by ansible/agent inventory probes; refreshed on demand.

CREATE TABLE IF NOT EXISTS host_hardware_profile (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    host_ip         VARCHAR(45)  NOT NULL,
    hostname        VARCHAR(200) DEFAULT NULL,
    os_name         VARCHAR(100) DEFAULT NULL,        -- "Debian GNU/Linux 13 (trixie)"
    kernel          VARCHAR(64)  DEFAULT NULL,
    arch            VARCHAR(16)  DEFAULT NULL,
    cpu_model       VARCHAR(200) DEFAULT NULL,
    cpu_cores       SMALLINT UNSIGNED DEFAULT NULL,
    mem_total_kb    BIGINT UNSIGNED DEFAULT NULL,
    mem_total_gb    DECIMAL(8,1) DEFAULT NULL,        -- denormalized for UI
    disk_total_gb   INT UNSIGNED DEFAULT NULL,
    virt_capable    TINYINT(1)   DEFAULT 0,           -- 1 if vmx/svm flags present
    kvm_loaded      TINYINT(1)   DEFAULT 0,           -- 1 if kvm module loaded
    primary_ip      VARCHAR(45)  DEFAULT NULL,
    ifaces_json     JSON         DEFAULT NULL,        -- [{name,ip,mask}]
    uptime_secs     BIGINT UNSIGNED DEFAULT NULL,
    notes           TEXT         DEFAULT NULL,
    profiled_at     DATETIME     DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_hhp_host_ip (host_ip),
    KEY idx_hhp_profiled (profiled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

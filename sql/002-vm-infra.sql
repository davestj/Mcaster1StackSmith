-- StackSmith VM Infrastructure Migration
-- Creates: security_groups, security_group_rules, instance_security_groups, mc1_volumes
-- Updates: kvm_templates os_family enum, kvm_hosts add agent fields

-- ── Security Groups ──
CREATE TABLE IF NOT EXISTS security_groups (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    description TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sg_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS security_group_rules (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    security_group_id INT UNSIGNED NOT NULL,
    direction ENUM('inbound','outbound') NOT NULL DEFAULT 'inbound',
    protocol ENUM('tcp','udp','icmp','all') NOT NULL DEFAULT 'tcp',
    port_from INT DEFAULT NULL,
    port_to INT DEFAULT NULL,
    cidr VARCHAR(50) DEFAULT '0.0.0.0/0',
    description VARCHAR(200) DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    KEY idx_sgr_group (security_group_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS instance_security_groups (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    instance_name VARCHAR(200) NOT NULL,
    host_name VARCHAR(100) NOT NULL,
    security_group_id INT UNSIGNED NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_isg (instance_name, host_name, security_group_id),
    KEY idx_isg_group (security_group_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── MC1Vol Volumes ──
CREATE TABLE IF NOT EXISTS mc1_volumes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    size_gb INT NOT NULL DEFAULT 10,
    filesystem ENUM('ext4','xfs','ntfs','btrfs') DEFAULT 'ext4',
    encrypted TINYINT(1) DEFAULT 0,
    vault_path VARCHAR(200) DEFAULT NULL,
    status ENUM('available','in-use','creating','error') DEFAULT 'available',
    instance_name VARCHAR(200) DEFAULT NULL,
    host_name VARCHAR(100) DEFAULT NULL,
    vm_name VARCHAR(200) DEFAULT NULL,
    mount_point VARCHAR(200) DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_vol_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Update kvm_templates to support all OS families ──
ALTER TABLE kvm_templates
    MODIFY COLUMN os_family ENUM('debian','ubuntu','centos','fedora','rocky','alpine','linux','windows','bsd') NOT NULL DEFAULT 'linux';

-- ── Add agent fields to kvm_hosts ──
ALTER TABLE kvm_hosts
    ADD COLUMN IF NOT EXISTS agent_enabled TINYINT(1) DEFAULT 0 AFTER status,
    ADD COLUMN IF NOT EXISTS agent_port INT DEFAULT 9590 AFTER agent_enabled,
    ADD COLUMN IF NOT EXISTS agent_scheme ENUM('https','http') DEFAULT 'https' AFTER agent_port,
    ADD COLUMN IF NOT EXISTS dns_alias VARCHAR(100) DEFAULT NULL AFTER hostname,
    ADD COLUMN IF NOT EXISTS os_name VARCHAR(100) DEFAULT NULL AFTER dns_alias,
    ADD COLUMN IF NOT EXISTS disk_tb DECIMAL(5,1) DEFAULT 0 AFTER mem_total_gb;

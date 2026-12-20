-- Resource Groups — Azure-style resource organization
-- Groups hosts, VMs, clusters, and services into manageable units

CREATE TABLE IF NOT EXISTS resource_groups (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    description TEXT DEFAULT NULL,
    tags JSON DEFAULT NULL,
    color VARCHAR(7) DEFAULT '#3b82f6',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rg_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS resource_group_members (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    resource_group_id INT UNSIGNED NOT NULL,
    resource_type ENUM('host','vm','cluster','dns_server','mail_server','service') NOT NULL,
    resource_id VARCHAR(200) NOT NULL,
    resource_name VARCHAR(200) NOT NULL,
    added_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rgm (resource_group_id, resource_type, resource_id),
    KEY idx_rgm_group (resource_group_id),
    KEY idx_rgm_type (resource_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Agent configurations — per host or per resource group
CREATE TABLE IF NOT EXISTS agent_configs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    target_type ENUM('host','resource_group') NOT NULL,
    target_id VARCHAR(200) NOT NULL,
    config_key VARCHAR(100) NOT NULL,
    config_value TEXT NOT NULL,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ac (target_type, target_id, config_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Seed default resource groups
INSERT IGNORE INTO resource_groups (name, description, color) VALUES
('rg-kvm-production', 'KVM hypervisors — primary compute', '#3b82f6'),
('rg-hyperv-lab', 'Hyper-V hypervisors — Windows lab', '#f59e0b'),
('rg-k8s-mcaster1k8', 'Kubernetes cluster mcaster1k8 (5 nodes)', '#22c55e'),
('rg-k8s-mc1ks', 'Kubernetes cluster MC1KS on GRRCORE (4 nodes)', '#8b5cf6'),
('rg-dns-cluster', 'DNS server cluster (primary + secondary + tertiary)', '#06b6d4'),
('rg-mail', 'Mail infrastructure (mc1-mail)', '#ec4899');

-- Seed members
INSERT IGNORE INTO resource_group_members (resource_group_id, resource_type, resource_id, resource_name) VALUES
(1, 'host', 'mc1desktop', 'mc1desktop'),
(1, 'host', 'mc1-kvm-1', 'mc1-kvm-1'),
(1, 'host', 'gitlocal', 'gitlocal'),
(2, 'host', 'SPIRITWALKER', 'SPIRITWALKER'),
(2, 'host', 'GRRCORE', 'GRRCORE'),
(2, 'host', 'CASTERCLUB', 'CASTERCLUB'),
(5, 'dns_server', 'mc1desktop', 'mc1desktop (Primary BIND)'),
(5, 'dns_server', 'mc1-kvm-1', 'mc1-kvm-1 (Secondary BIND)'),
(5, 'dns_server', 'CASTERCLUB', 'CASTERCLUB (Tertiary Unbound)'),
(6, 'mail_server', 'mc1-mail', 'mc1-mail (Postfix+Dovecot)');

-- Seed default agent configs
INSERT IGNORE INTO agent_configs (target_type, target_id, config_key, config_value) VALUES
('resource_group', 'rg-kvm-production', 'poll_interval', '30'),
('resource_group', 'rg-kvm-production', 'features', 'vm_inventory,storage_detect,profile'),
('resource_group', 'rg-hyperv-lab', 'poll_interval', '60'),
('resource_group', 'rg-hyperv-lab', 'features', 'vm_inventory,storage_detect,profile'),
('resource_group', 'rg-dns-cluster', 'poll_interval', '30'),
('resource_group', 'rg-dns-cluster', 'features', 'dns_stats,zone_sync');

-- MC1 ElasticRoutes — VLAN networking + IP pool management
-- Replaces "Elastic IPs" with homelab-appropriate VLAN-based networking

CREATE TABLE IF NOT EXISTS mc1_vnets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    description TEXT DEFAULT NULL,
    vlan_id INT DEFAULT NULL,
    cidr VARCHAR(50) NOT NULL,
    gateway VARCHAR(45) DEFAULT NULL,
    dns_servers VARCHAR(200) DEFAULT '10.3.3.179',
    bridge_name VARCHAR(50) DEFAULT NULL,
    dhcp_enabled TINYINT(1) DEFAULT 1,
    dhcp_start VARCHAR(45) DEFAULT NULL,
    dhcp_end VARCHAR(45) DEFAULT NULL,
    status ENUM('active','inactive','reserved') DEFAULT 'active',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_vnet_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mc1_ip_allocations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    vnet_id INT UNSIGNED NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    allocation_type ENUM('static','dhcp','reserved') NOT NULL DEFAULT 'static',
    assigned_to VARCHAR(200) DEFAULT NULL,
    assigned_type ENUM('vm','host','service','manual') DEFAULT 'manual',
    mac_address VARCHAR(17) DEFAULT NULL,
    hostname VARCHAR(200) DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    allocated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    released_at DATETIME DEFAULT NULL,
    UNIQUE KEY uq_ip (vnet_id, ip_address),
    KEY idx_assigned (assigned_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Seed with our existing VLANs
INSERT IGNORE INTO mc1_vnets (name, description, vlan_id, cidr, gateway, bridge_name, dhcp_start, dhcp_end) VALUES
('vnet-main', 'Main LAN — all hypervisors + services', NULL, '10.3.3.0/24', '10.3.3.1', 'br0', '10.3.3.100', '10.3.3.250'),
('vnet-main-ext', 'Main LAN extended subnet', NULL, '10.3.2.0/24', '10.3.2.1', 'br0', '10.3.2.100', '10.3.2.250'),
('vnet-k8s', 'VLAN 2 — Kubernetes cluster network', 2, '10.33.1.0/24', '10.33.1.1', 'brvlan2', '10.33.1.100', '10.33.1.250'),
('vnet-lab', 'VLAN 4 — Lab / Hyper-V / experimental', 4, '10.5.4.0/23', '10.5.4.1', 'brvlan4', '10.5.4.100', '10.5.5.250');

-- Seed known IP allocations
INSERT IGNORE INTO mc1_ip_allocations (vnet_id, ip_address, allocation_type, assigned_to, assigned_type, hostname) VALUES
(1, '10.3.3.179', 'static', 'mc1desktop', 'host', 'mc1desktop'),
(1, '10.3.3.228', 'static', 'mc1-kvm-1', 'host', 'mc1-kvm-1'),
(1, '10.3.3.16', 'static', 'gitlocal', 'host', 'gitlocal'),
(1, '10.3.3.229', 'static', 'SPIRITWALKER', 'host', 'SPIRITWALKER'),
(1, '10.3.3.30', 'static', 'mc1-mail', 'service', 'mc1-mail'),
(2, '10.3.2.152', 'static', 'CASTERCLUB', 'host', 'CASTERCLUB'),
(4, '10.5.5.41', 'static', 'GRRCORE', 'host', 'GRRCORE'),
(4, '10.5.5.130', 'static', 'mc1ks-admin', 'vm', 'mc1ks-admin'),
(4, '10.5.5.131', 'static', 'mc1ks-node-0', 'vm', 'mc1ks-node-0'),
(4, '10.5.5.132', 'static', 'mc1ks-node-1', 'vm', 'mc1ks-node-1'),
(4, '10.5.5.133', 'static', 'mc1ks-node-2', 'vm', 'mc1ks-node-2');

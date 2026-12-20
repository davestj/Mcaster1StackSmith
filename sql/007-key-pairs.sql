-- SSH Key Pairs — generate, store in Vault, inject into VMs

CREATE TABLE IF NOT EXISTS ssh_key_pairs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    fingerprint VARCHAR(100) NOT NULL,
    public_key TEXT NOT NULL,
    key_type ENUM('rsa','ed25519','ecdsa') NOT NULL DEFAULT 'ed25519',
    key_bits INT DEFAULT 256,
    vault_path VARCHAR(200) DEFAULT NULL,
    created_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_kp_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Track which key is assigned to which VM
CREATE TABLE IF NOT EXISTS vm_key_assignments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    vm_name VARCHAR(200) NOT NULL,
    host_name VARCHAR(100) NOT NULL,
    key_pair_id INT UNSIGNED NOT NULL,
    injected_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    KEY idx_vka_vm (vm_name, host_name),
    KEY idx_vka_key (key_pair_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

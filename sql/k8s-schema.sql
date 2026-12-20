-- StackSmith K8s + KVM + Helm + MinIO Schema Extensions
-- mcaster1k8 cluster management, VM provisioning, Helm repo, S3 storage
-- Extends base schema.sql

USE mcaster1_stacksmith;

-- ── K8s Node State ─────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS k8s_nodes (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    name            VARCHAR(100) NOT NULL,
    ip_address      VARCHAR(45) NOT NULL,
    role            VARCHAR(50) NOT NULL DEFAULT 'worker',
    status          ENUM('Ready','NotReady','Unknown','Cordoned') NOT NULL DEFAULT 'Unknown',
    cpu_capacity    INT NOT NULL DEFAULT 0,
    mem_capacity_mb INT NOT NULL DEFAULT 0,
    disk_capacity_gb INT NOT NULL DEFAULT 0,
    cpu_used_m      INT DEFAULT NULL,
    mem_used_mb     INT DEFAULT NULL,
    pod_count       INT DEFAULT 0,
    kubelet_version VARCHAR(20) DEFAULT NULL,
    runtime_version VARCHAR(50) DEFAULT NULL,
    os_image        VARCHAR(100) DEFAULT NULL,
    labels_json     TEXT DEFAULT NULL,
    taints_json     TEXT DEFAULT NULL,
    kvm_host        VARCHAR(100) DEFAULT NULL,
    kvm_vm_name     VARCHAR(100) DEFAULT NULL,
    last_heartbeat  DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_cluster_node (cluster_id, name),
    KEY idx_status (status)
) ENGINE=InnoDB;

-- ── K8s Namespace State ────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS k8s_namespaces (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    name            VARCHAR(100) NOT NULL,
    status          VARCHAR(20) NOT NULL DEFAULT 'Active',
    pod_count       INT DEFAULT 0,
    svc_count       INT DEFAULT 0,
    labels_json     TEXT DEFAULT NULL,
    resource_quota_json TEXT DEFAULT NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_cluster_ns (cluster_id, name)
) ENGINE=InnoDB;

-- ── K8s Workloads (Deployments, StatefulSets, DaemonSets, Jobs) ────────────

CREATE TABLE IF NOT EXISTS k8s_workloads (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    namespace       VARCHAR(100) NOT NULL,
    kind            ENUM('Deployment','StatefulSet','DaemonSet','Job','CronJob') NOT NULL,
    name            VARCHAR(200) NOT NULL,
    replicas_desired INT DEFAULT 0,
    replicas_ready  INT DEFAULT 0,
    replicas_available INT DEFAULT 0,
    image           VARCHAR(500) DEFAULT NULL,
    strategy        VARCHAR(50) DEFAULT NULL,
    labels_json     TEXT DEFAULT NULL,
    conditions_json TEXT DEFAULT NULL,
    created_at      DATETIME DEFAULT NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_workload (cluster_id, namespace, kind, name)
) ENGINE=InnoDB;

-- ── K8s Services ───────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS k8s_services (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    namespace       VARCHAR(100) NOT NULL,
    name            VARCHAR(200) NOT NULL,
    type            ENUM('ClusterIP','NodePort','LoadBalancer','ExternalName') NOT NULL,
    cluster_ip      VARCHAR(45) DEFAULT NULL,
    external_ip     VARCHAR(45) DEFAULT NULL,
    ports_json      TEXT DEFAULT NULL,
    selector_json   TEXT DEFAULT NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_svc (cluster_id, namespace, name)
) ENGINE=InnoDB;

-- ── K8s Ingress ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS k8s_ingresses (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    namespace       VARCHAR(100) NOT NULL,
    name            VARCHAR(200) NOT NULL,
    class           VARCHAR(50) DEFAULT NULL,
    hosts_json      TEXT DEFAULT NULL,
    tls_json        TEXT DEFAULT NULL,
    rules_json      TEXT DEFAULT NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ingress (cluster_id, namespace, name)
) ENGINE=InnoDB;

-- ── K8s ConfigMaps & Secrets (metadata only, NOT secret data) ──────────────

CREATE TABLE IF NOT EXISTS k8s_configdata (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    namespace       VARCHAR(100) NOT NULL,
    kind            ENUM('ConfigMap','Secret') NOT NULL,
    name            VARCHAR(200) NOT NULL,
    data_keys       TEXT DEFAULT NULL,
    type            VARCHAR(100) DEFAULT NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_configdata (cluster_id, namespace, kind, name)
) ENGINE=InnoDB;

-- ── K8s Persistent Volumes & Claims ────────────────────────────────────────

CREATE TABLE IF NOT EXISTS k8s_storage (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    kind            ENUM('PersistentVolume','PersistentVolumeClaim','StorageClass') NOT NULL,
    namespace       VARCHAR(100) DEFAULT NULL,
    name            VARCHAR(200) NOT NULL,
    storage_class   VARCHAR(100) DEFAULT NULL,
    capacity        VARCHAR(20) DEFAULT NULL,
    access_modes    VARCHAR(100) DEFAULT NULL,
    status          VARCHAR(20) DEFAULT NULL,
    bound_claim     VARCHAR(200) DEFAULT NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_storage (cluster_id, kind, COALESCE(namespace,''), name)
) ENGINE=InnoDB;

-- ── K8s Network Policies ───────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS k8s_netpolicies (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    namespace       VARCHAR(100) NOT NULL,
    name            VARCHAR(200) NOT NULL,
    policy_json     MEDIUMTEXT DEFAULT NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_netpol (cluster_id, namespace, name)
) ENGINE=InnoDB;

-- ── K8s Events (rolling window) ───────────────────────────────────────────

CREATE TABLE IF NOT EXISTS k8s_events (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    namespace       VARCHAR(100) NOT NULL,
    kind            VARCHAR(50) DEFAULT NULL,
    name            VARCHAR(200) DEFAULT NULL,
    type            ENUM('Normal','Warning') NOT NULL DEFAULT 'Normal',
    reason          VARCHAR(100) DEFAULT NULL,
    message         TEXT DEFAULT NULL,
    source          VARCHAR(100) DEFAULT NULL,
    first_seen      DATETIME DEFAULT NULL,
    last_seen       DATETIME DEFAULT NULL,
    count           INT DEFAULT 1,
    KEY idx_cluster (cluster_id),
    KEY idx_last (last_seen),
    KEY idx_type (type)
) ENGINE=InnoDB;

-- ── Helm Releases ──────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS helm_releases (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    namespace       VARCHAR(100) NOT NULL,
    name            VARCHAR(200) NOT NULL,
    chart           VARCHAR(200) NOT NULL,
    chart_version   VARCHAR(50) DEFAULT NULL,
    app_version     VARCHAR(50) DEFAULT NULL,
    status          VARCHAR(20) NOT NULL DEFAULT 'deployed',
    revision        INT NOT NULL DEFAULT 1,
    values_json     MEDIUMTEXT DEFAULT NULL,
    notes           TEXT DEFAULT NULL,
    deployed_at     DATETIME DEFAULT NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_release (cluster_id, namespace, name)
) ENGINE=InnoDB;

-- ── Helm Chart Repository ──────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS helm_repos (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100) NOT NULL,
    url             VARCHAR(500) NOT NULL,
    type            ENUM('default','oci','s3') NOT NULL DEFAULT 'default',
    s3_bucket       VARCHAR(100) DEFAULT NULL,
    s3_region       VARCHAR(50) DEFAULT NULL,
    auth_type       ENUM('none','basic','token','s3') NOT NULL DEFAULT 'none',
    credential_id   INT UNSIGNED DEFAULT NULL,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    last_indexed    DATETIME DEFAULT NULL,
    chart_count     INT DEFAULT 0,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_repo (name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS helm_charts (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    repo_id         INT UNSIGNED NOT NULL,
    name            VARCHAR(200) NOT NULL,
    version         VARCHAR(50) NOT NULL,
    app_version     VARCHAR(50) DEFAULT NULL,
    description     TEXT DEFAULT NULL,
    icon_url        VARCHAR(500) DEFAULT NULL,
    keywords_json   TEXT DEFAULT NULL,
    digest          VARCHAR(128) DEFAULT NULL,
    created_at      DATETIME DEFAULT NULL,
    KEY idx_repo (repo_id),
    KEY idx_name (name),
    UNIQUE KEY uq_chart_version (repo_id, name, version)
) ENGINE=InnoDB;

-- ── KVM VM Management ──────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS kvm_hosts (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100) NOT NULL,
    hostname        VARCHAR(200) NOT NULL,
    ip_address      VARCHAR(45) NOT NULL,
    ssh_user        VARCHAR(50) NOT NULL DEFAULT 'dstjohn',
    ssh_key_path    VARCHAR(500) DEFAULT NULL,
    cpu_total       INT DEFAULT 0,
    mem_total_gb    DECIMAL(10,1) DEFAULT 0,
    disk_total_gb   INT DEFAULT 0,
    cpu_used        INT DEFAULT 0,
    mem_used_gb     DECIMAL(10,1) DEFAULT 0,
    vm_count        INT DEFAULT 0,
    libvirt_uri     VARCHAR(500) DEFAULT 'qemu:///system',
    hypervisor_type ENUM('kvm','hyperv') NOT NULL DEFAULT 'kvm',
    status          ENUM('online','offline','maintenance') NOT NULL DEFAULT 'offline',
    last_ping       DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_host (hostname)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS kvm_vms (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    host_id         INT UNSIGNED NOT NULL,
    name            VARCHAR(200) NOT NULL,
    domain_name     VARCHAR(200) DEFAULT NULL,
    state           ENUM('running','shutoff','paused','crashed','unknown') NOT NULL DEFAULT 'unknown',
    vcpu            INT NOT NULL DEFAULT 2,
    mem_mb          INT NOT NULL DEFAULT 2048,
    disk_gb         INT NOT NULL DEFAULT 40,
    os_variant      VARCHAR(100) DEFAULT NULL,
    golden_template VARCHAR(200) DEFAULT NULL,
    ip_address      VARCHAR(45) DEFAULT NULL,
    mac_address      VARCHAR(17) DEFAULT NULL,
    network_bridge  VARCHAR(50) DEFAULT NULL,
    k8s_role        ENUM('control-plane','worker','none') DEFAULT 'none',
    k8s_cluster_id  INT UNSIGNED DEFAULT NULL,
    k8s_node_name   VARCHAR(100) DEFAULT NULL,
    cloud_init_done TINYINT(1) DEFAULT 0,
    ad_joined       TINYINT(1) DEFAULT 0,
    ssl_certs_deployed TINYINT(1) DEFAULT 0,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_host (host_id),
    KEY idx_state (state),
    KEY idx_k8s (k8s_cluster_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS kvm_templates (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(200) NOT NULL,
    os_family       ENUM('debian','ubuntu','centos','fedora','rocky','alpine') NOT NULL,
    os_version      VARCHAR(50) NOT NULL,
    vhdx_path       VARCHAR(500) DEFAULT NULL,
    qcow2_path      VARCHAR(500) DEFAULT NULL,
    min_cpu         INT NOT NULL DEFAULT 2,
    min_mem_mb      INT NOT NULL DEFAULT 2048,
    min_disk_gb     INT NOT NULL DEFAULT 20,
    default_user    VARCHAR(50) NOT NULL DEFAULT 'bthlops',
    cloud_init      TINYINT(1) NOT NULL DEFAULT 1,
    packages_json   TEXT DEFAULT NULL,
    description     TEXT DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_template (name)
) ENGINE=InnoDB;

-- ── VM Instance Sizes (micro, small, medium, large, xlarge) ────────────────

CREATE TABLE IF NOT EXISTS kvm_instance_sizes (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(50) NOT NULL,
    label           VARCHAR(100) NOT NULL,
    vcpu            INT NOT NULL,
    mem_mb          INT NOT NULL,
    disk_gb         INT NOT NULL,
    recommended_for TEXT DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_size (name)
) ENGINE=InnoDB;

INSERT IGNORE INTO kvm_instance_sizes (name, label, vcpu, mem_mb, disk_gb, recommended_for) VALUES
('micro',  'Micro (2C/2G/20G)',    2,  2048,  20, 'Test VMs, CI runners, lightweight services'),
('small',  'Small (4C/4G/40G)',    4,  4096,  40, 'Dev VMs, small services, build agents'),
('medium', 'Medium (8C/8G/80G)',   8,  8192,  80, 'K8s workers, database servers, CI builders'),
('large',  'Large (12C/16G/160G)', 12, 16384, 160, 'K8s control plane, monitoring, heavy workloads'),
('xlarge', 'XLarge (16C/32G/256G)',16, 32768, 256, 'Desktop builders, GPU workloads, large databases');

-- ── MinIO S3 Integration ───────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS s3_endpoints (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100) NOT NULL,
    endpoint_url    VARCHAR(500) NOT NULL,
    admin_url       VARCHAR(500) DEFAULT NULL,
    region          VARCHAR(50) NOT NULL DEFAULT 'bthlcorp-lab-1',
    access_key      VARCHAR(128) DEFAULT NULL,
    secret_key_encrypted VARCHAR(500) DEFAULT NULL,
    tls_ca_path     VARCHAR(500) DEFAULT NULL,
    is_default      TINYINT(1) NOT NULL DEFAULT 0,
    status          ENUM('connected','unreachable','auth_error') NOT NULL DEFAULT 'unreachable',
    last_ping       DATETIME DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_endpoint (name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS s3_buckets (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    endpoint_id     INT UNSIGNED NOT NULL,
    name            VARCHAR(100) NOT NULL,
    purpose         VARCHAR(200) DEFAULT NULL,
    versioning      TINYINT(1) NOT NULL DEFAULT 0,
    size_bytes      BIGINT DEFAULT 0,
    object_count    INT DEFAULT 0,
    policy_json     TEXT DEFAULT NULL,
    lifecycle_json  TEXT DEFAULT NULL,
    last_scanned    DATETIME DEFAULT NULL,
    KEY idx_endpoint (endpoint_id),
    UNIQUE KEY uq_bucket (endpoint_id, name)
) ENGINE=InnoDB;

-- ── StackSmith Agent ───────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS agents (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100) NOT NULL,
    agent_type      ENUM('k8s-internal','k8s-external','kvm-host','cloud') NOT NULL,
    cluster_id      INT UNSIGNED DEFAULT NULL,
    host_id         INT UNSIGNED DEFAULT NULL,
    pod_name        VARCHAR(200) DEFAULT NULL,
    pod_namespace   VARCHAR(100) DEFAULT NULL,
    version         VARCHAR(20) DEFAULT NULL,
    api_token_hash  VARCHAR(128) DEFAULT NULL,
    last_heartbeat  DATETIME DEFAULT NULL,
    status          ENUM('active','stale','disconnected') NOT NULL DEFAULT 'disconnected',
    capabilities_json TEXT DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_agent (name)
) ENGINE=InnoDB;

-- ── MetalLB Configuration ──────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS metallb_pools (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cluster_id      INT UNSIGNED NOT NULL,
    name            VARCHAR(100) NOT NULL,
    addresses       VARCHAR(200) NOT NULL,
    mode            ENUM('L2','BGP') NOT NULL DEFAULT 'L2',
    auto_assign     TINYINT(1) NOT NULL DEFAULT 1,
    ips_allocated   INT DEFAULT 0,
    ips_total       INT DEFAULT 0,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pool (cluster_id, name)
) ENGINE=InnoDB;

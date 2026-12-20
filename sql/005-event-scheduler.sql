-- Event Scheduler / Task Manager
-- Schedule tasks for execution on target hosts, groups, or roles

CREATE TABLE IF NOT EXISTS scheduled_tasks (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    task_type ENUM('exec','deploy','profile','role_add','role_remove','script','restart_agent') NOT NULL DEFAULT 'exec',
    target_type ENUM('host','resource_group','role','all') NOT NULL DEFAULT 'host',
    target_id VARCHAR(200) NOT NULL,
    payload JSON NOT NULL,
    schedule_type ENUM('immediate','once','cron') NOT NULL DEFAULT 'immediate',
    cron_expression VARCHAR(100) DEFAULT NULL,
    scheduled_at DATETIME DEFAULT NULL,
    status ENUM('pending','running','completed','failed','cancelled') DEFAULT 'pending',
    created_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    started_at DATETIME DEFAULT NULL,
    completed_at DATETIME DEFAULT NULL,
    KEY idx_st_status (status),
    KEY idx_st_target (target_type, target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS task_results (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    task_id INT UNSIGNED NOT NULL,
    host_name VARCHAR(100) NOT NULL,
    exit_code INT DEFAULT NULL,
    stdout TEXT DEFAULT NULL,
    stderr TEXT DEFAULT NULL,
    duration_ms INT DEFAULT NULL,
    executed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    KEY idx_tr_task (task_id),
    KEY idx_tr_host (host_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

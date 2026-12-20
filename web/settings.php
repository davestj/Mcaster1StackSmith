<?php
$page_id = 'settings'; $page_title = 'Settings';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

$configPath = '/opt/stacksmith/etc/stacksmith.yaml';
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'save_yaml' && $user['role'] === 'admin') {
        $yaml = $_POST['yaml_content'] ?? '';
        if (strlen($yaml) > 100) {
            // Validate YAML syntax via PHP
            $tmpfile = tempnam('/tmp', 'ss_yaml_');
            file_put_contents($tmpfile, $yaml);
            $check = shell_exec("python3 -c 'import yaml; yaml.safe_load(open(\"" . escapeshellarg($tmpfile) . "\"))' 2>&1");
            unlink($tmpfile);
            if (empty(trim($check))) {
                file_put_contents($configPath, $yaml);
                $msg = 'Configuration saved. Restart the StackSmith daemon to apply changes.';
                audit_log($user['id'], 'settings.save_yaml', 'config', 'stacksmith.yaml', 'YAML config updated');
            } else {
                $msg = 'YAML syntax error: ' . htmlspecialchars($check);
            }
        }
    } elseif ($action === 'save_obs_urls' && $user['role'] === 'admin') {
        $obs_keys = ['grafana_url', 'grafana_url_2', 'prometheus_url', 'alertmanager_url', 'loki_url'];
        foreach ($obs_keys as $k) {
            $val = trim($_POST[$k] ?? '');
            db_run("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?", [$k, $val, $val]);
        }
        audit_log($user['id'], 'settings.observability', 'config', 'obs_urls', 'Observability URLs updated');
        $msg = 'Observability URLs saved.';
    } elseif ($action === 'restart_daemon' && $user['role'] === 'admin') {
        shell_exec('sudo systemctl restart stacksmith 2>&1');
        audit_log($user['id'], 'settings.restart', 'service', 'stacksmith', 'Daemon restarted');
        $msg = 'StackSmith daemon restart initiated. Page will reload in 5 seconds.';
        header('Refresh: 5; url=/settings.php');
    }
}

$yamlContent = file_exists($configPath) ? file_get_contents($configPath) : '# Config not found';
$daemonStatus = trim(shell_exec('systemctl is-active stacksmith 2>/dev/null') ?? 'unknown');
$daemonPid = trim(shell_exec('systemctl show stacksmith -p MainPID --value 2>/dev/null') ?? '?');
$daemonUptime = trim(shell_exec("ps -p $daemonPid -o etime= 2>/dev/null") ?? '?');
?>
<div class="page-header">
    <h1>Settings</h1>
    <p>StackSmith configuration, daemon management, and system settings.</p>
</div>
<?php if ($msg): ?><div class="alert" style="background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.3);border-radius:8px;padding:.6rem 1rem;margin-bottom:1rem;color:var(--accent);font-size:.85rem"><?= h($msg) ?></div><?php endif; ?>

<div class="grid-2">
    <div class="card">
        <div class="card-header">Daemon Status</div>
        <table>
            <tr><td>Service</td><td><span class="badge <?= $daemonStatus === 'active' ? 'badge-running' : 'badge-stopped' ?>"><?= h($daemonStatus) ?></span></td></tr>
            <tr><td>PID</td><td><code><?= h($daemonPid) ?></code></td></tr>
            <tr><td>Uptime</td><td><?= h($daemonUptime) ?></td></tr>
            <tr><td>Version</td><td>v<?= h(SS_APP_VERSION) ?></td></tr>
            <tr><td>Architecture</td><td>Celenite Stack (C++ + PHP-FPM)</td></tr>
            <tr><td>Port</td><td>9580 (HTTPS)</td></tr>
            <tr><td>Config</td><td><code><?= h($configPath) ?></code></td></tr>
        </table>
        <?php if ($user['role'] === 'admin'): ?>
        <form method="POST" style="padding:.5rem 1rem 1rem">
            <input type="hidden" name="action" value="restart_daemon">
            <button type="submit" class="btn btn-primary btn-sm" onclick="return confirm('Restart the StackSmith daemon? You will be briefly disconnected.')">Restart Daemon</button>
        </form>
        <?php endif; ?>
    </div>
    <div class="card">
        <div class="card-header">System Info</div>
        <table>
            <tr><td>Hostname</td><td><code><?= h(gethostname()) ?></code></td></tr>
            <tr><td>PHP</td><td><?= h(PHP_VERSION) ?></td></tr>
            <tr><td>Database</td><td>MariaDB &bull; <?= h(SS_DB_NAME) ?></td></tr>
            <tr><td>DNS</td><td><code>stacksmith.mcaster1.local</code></td></tr>
            <tr><td>TLS</td><td>star.mcaster1.local wildcard</td></tr>
            <tr><td>K8s Cluster</td><td>mcaster1k8 (10.3.3.4:6443)</td></tr>
            <tr><td>MC1OS Endpoint</td><td>s3.bthlcorp.local</td></tr>
        </table>
    </div>
</div>

<?php if ($user['role'] === 'admin'):
    $obs_fields = [
        'grafana_url' => 'Grafana (Primary)',
        'grafana_url_2' => 'Grafana (Secondary)',
        'prometheus_url' => 'Prometheus',
        'alertmanager_url' => 'AlertManager',
        'loki_url' => 'Loki',
    ];
    $obs_vals = [];
    foreach (array_keys($obs_fields) as $k) {
        $obs_vals[$k] = db_scalar("SELECT setting_value FROM settings WHERE setting_key = ?", [$k]) ?: '';
    }
?>
<div class="card" style="margin-top:1rem">
    <div class="card-header">Observability — Service URLs</div>
    <form method="POST" style="padding:1rem">
        <input type="hidden" name="action" value="save_obs_urls">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:.6rem">
            <?php foreach ($obs_fields as $key => $label): ?>
            <div>
                <label style="font-size:.75rem;font-weight:600;color:var(--text-secondary, #6b7280);display:block;margin-bottom:.2rem"><?= h($label) ?></label>
                <input type="url" name="<?= h($key) ?>" value="<?= h($obs_vals[$key]) ?>" placeholder="http://host:port" style="width:100%;padding:.45rem .6rem;background:var(--bg, #070714);border:1px solid var(--border, #1c1c42);border-radius:6px;color:var(--text, #e2e8f0);font-size:.82rem;font-family:var(--mono)">
            </div>
            <?php endforeach; ?>
        </div>
        <button type="submit" class="btn btn-primary btn-sm" style="margin-top:.8rem">Save URLs</button>
    </form>
</div>

<div class="card" style="margin-top:1rem">
    <div class="card-header">Configuration — stacksmith.yaml</div>
    <form method="POST">
        <input type="hidden" name="action" value="save_yaml">
        <textarea name="yaml_content" style="width:100%;min-height:400px;background:var(--bg);border:1px solid var(--border);border-radius:0 0 var(--radius) var(--radius);color:var(--text);font-family:var(--mono);font-size:.82rem;padding:1rem;resize:vertical;outline:none;line-height:1.6"><?= htmlspecialchars($yamlContent) ?></textarea>
        <div style="padding:.5rem 1rem 1rem;display:flex;gap:.5rem">
            <button type="submit" class="btn btn-primary btn-sm">Save Configuration</button>
            <span style="color:var(--text-muted);font-size:.78rem;padding-top:6px">Changes require daemon restart to take effect</span>
        </div>
    </form>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

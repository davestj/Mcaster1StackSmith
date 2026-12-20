<?php
$page_id = 'preferences'; $page_title = 'External Tools & Preferences';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

// Ensure table exists
db_run("CREATE TABLE IF NOT EXISTS external_tools (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    category ENUM('identity','ci_cd','monitoring','security','storage','other') NOT NULL DEFAULT 'other',
    url VARCHAR(500) NOT NULL,
    icon VARCHAR(50) DEFAULT NULL,
    description TEXT DEFAULT NULL,
    auth_type ENUM('none','basic','token','oidc','ad') DEFAULT 'none',
    credential_id INT UNSIGNED DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tool (name)
) ENGINE=InnoDB");

// Handle form submissions
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'add_tool' && $user['role'] === 'admin') {
        $name = trim($_POST['name'] ?? '');
        $url = trim($_POST['url'] ?? '');
        $cat = $_POST['category'] ?? 'other';
        $desc = trim($_POST['description'] ?? '');
        $icon = trim($_POST['icon'] ?? '');
        if ($name && $url) {
            db_run("INSERT INTO external_tools (name, category, url, icon, description) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE url=VALUES(url), category=VALUES(category), description=VALUES(description), icon=VALUES(icon)",
                [$name, $cat, $url, $icon, $desc]);
            $msg = "Tool '$name' saved.";
            audit_log($user['id'], 'tools.add', 'external_tool', $name, "Added/updated external tool: $url");
        }
    } elseif ($action === 'delete_tool' && $user['role'] === 'admin') {
        $id = (int)($_POST['tool_id'] ?? 0);
        if ($id > 0) { db_run("DELETE FROM external_tools WHERE id=?", [$id]); $msg = "Tool removed."; }
    } elseif ($action === 'toggle_tool' && $user['role'] === 'admin') {
        $id = (int)($_POST['tool_id'] ?? 0);
        if ($id > 0) db_run("UPDATE external_tools SET is_active = NOT is_active WHERE id=?", [$id]);
    }
}

// Seed defaults if empty
$count = db_row("SELECT COUNT(*) as c FROM external_tools")['c'];
if ($count == 0) {
    $defaults = [
        ['Keycloak', 'identity', 'http://10.3.3.4:30808', 'key', 'Identity & access management (OIDC, LDAP federation)', 'oidc'],
        ['Vault', 'security', 'http://10.3.3.4:30820', 'lock', 'Secrets management, PKI engine, dynamic credentials', 'token'],
        ['Grafana', 'monitoring', 'http://10.3.3.4:30300', 'chart', 'Metrics dashboards & visualization', 'basic'],
        ['Prometheus', 'monitoring', 'http://10.3.3.4:30900', 'pulse', 'Metrics collection & alerting', 'none'],
        ['AlertManager', 'monitoring', 'http://10.3.3.4:30903', 'bell', 'Alert routing & notification', 'none'],
        ['Jenkins (Fedora)', 'ci_cd', 'https://fedora-builder.mcaster1.local:8443', 'hammer', 'Fedora RPM build server', 'basic'],
        ['Jenkins (CentOS)', 'ci_cd', 'https://centos-builder.mcaster1.local:8443', 'hammer', 'CentOS Stream 10 RPM build server', 'basic'],
        ['GitLab', 'ci_cd', 'https://git.casterclub.local', 'git', 'Git repository & CI/CD pipelines', 'oidc'],
        ['MinIO Console', 'storage', 'https://s3-admin.bthlcorp.local', 'bucket', 'MC1OS object storage admin', 'basic'],
        ['Longhorn', 'storage', 'http://10.3.3.4:30500', 'disk', 'Distributed block storage dashboard', 'none'],
        ['Cockpit', 'other', 'https://mc1desktop:9090', 'terminal', 'Linux server management web console', 'ad'],
        ['System Portal', 'monitoring', 'https://mcaster1.local/system-details/', 'server', 'BTHL Infrastructure System Portal', 'basic'],
    ];
    foreach ($defaults as $i => $d) {
        db_run("INSERT IGNORE INTO external_tools (name, category, url, icon, description, auth_type, sort_order) VALUES (?,?,?,?,?,?,?)",
            [$d[0], $d[1], $d[2], $d[3], $d[4], $d[5], $i]);
    }
}

$tools = db_rows("SELECT * FROM external_tools ORDER BY category, sort_order, name");
$categories = [
    'identity' => ['label' => 'Identity & SSO', 'color' => '#8b5cf6'],
    'ci_cd' => ['label' => 'CI/CD & Build', 'color' => '#06b6d4'],
    'monitoring' => ['label' => 'Monitoring & Observability', 'color' => '#22c55e'],
    'security' => ['label' => 'Security & Secrets', 'color' => '#f59e0b'],
    'storage' => ['label' => 'Storage & Registry', 'color' => '#3b82f6'],
    'other' => ['label' => 'Other Tools', 'color' => '#94a3b8'],
];
$iconMap = ['key'=>'🔑','lock'=>'🔒','chart'=>'📊','pulse'=>'📈','bell'=>'🔔','hammer'=>'🔨','git'=>'📦','bucket'=>'🪣','disk'=>'💾','terminal'=>'🖥️','server'=>'🏗️'];
?>

<div class="page-header">
    <h1>External Tools & Preferences</h1>
    <p>Manage connections to Keycloak, Jenkins, Vault, GitLab, MinIO, and other infrastructure services.</p>
</div>

<?php if ($msg): ?><div class="alert" style="background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.3);border-radius:8px;padding:.6rem 1rem;margin-bottom:1rem;color:var(--accent);font-size:.85rem"><?= h($msg) ?></div><?php endif; ?>

<!-- Tool Cards by Category -->
<?php foreach ($categories as $catKey => $catInfo):
    $catTools = array_filter($tools, fn($t) => $t['category'] === $catKey);
    if (empty($catTools)) continue;
?>
<div style="margin-bottom:1.5rem">
    <h3 style="color:<?= $catInfo['color'] ?>;font-size:.88rem;margin-bottom:.6rem;display:flex;align-items:center;gap:.5rem">
        <span style="width:3px;height:16px;background:<?= $catInfo['color'] ?>;border-radius:2px"></span>
        <?= h($catInfo['label']) ?>
    </h3>
    <div class="grid-3">
        <?php foreach ($catTools as $t): ?>
        <div class="card tool-card <?= $t['is_active'] ? '' : 'tool-disabled' ?>" style="position:relative">
            <div style="display:flex;align-items:center;gap:.5rem;margin-bottom:.5rem">
                <span style="font-size:1.2em"><?= $iconMap[$t['icon'] ?? ''] ?? '🔧' ?></span>
                <strong style="flex:1"><?= h($t['name']) ?></strong>
                <span class="badge <?= $t['is_active'] ? 'badge-running' : 'badge-stopped' ?>" style="font-size:.65rem"><?= $t['is_active'] ? 'Active' : 'Disabled' ?></span>
            </div>
            <p style="font-size:.78rem;color:var(--text-muted);margin-bottom:.6rem"><?= h($t['description']) ?></p>
            <div style="display:flex;gap:.3rem;align-items:center">
                <a href="<?= h($t['url']) ?>" target="_blank" class="btn btn-sm btn-primary" style="flex:1;text-align:center">Open</a>
                <?php if ($user['role'] === 'admin'): ?>
                <form method="POST" style="display:inline"><input type="hidden" name="action" value="toggle_tool"><input type="hidden" name="tool_id" value="<?= $t['id'] ?>"><button class="btn btn-sm btn-ghost" title="Toggle"><?= $t['is_active'] ? '⏸' : '▶' ?></button></form>
                <form method="POST" style="display:inline" onsubmit="return confirm('Remove this tool?')"><input type="hidden" name="action" value="delete_tool"><input type="hidden" name="tool_id" value="<?= $t['id'] ?>"><button class="btn btn-sm btn-ghost" style="color:var(--red)" title="Delete">✕</button></form>
                <?php endif; ?>
            </div>
            <div style="font-size:.7rem;color:var(--text-muted);margin-top:.4rem;word-break:break-all"><code><?= h($t['url']) ?></code></div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endforeach; ?>

<!-- Add Tool Form -->
<?php if ($user['role'] === 'admin'): ?>
<div class="card" style="margin-top:1rem">
    <div class="card-header">Add External Tool</div>
    <form method="POST" style="padding:1rem;display:grid;grid-template-columns:1fr 1fr;gap:.8rem">
        <input type="hidden" name="action" value="add_tool">
        <div>
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.2rem">Name</label>
            <input type="text" name="name" required style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text)">
        </div>
        <div>
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.2rem">URL</label>
            <input type="url" name="url" required style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text)">
        </div>
        <div>
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.2rem">Category</label>
            <select name="category" style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text)">
                <?php foreach ($categories as $k => $v): ?><option value="<?= $k ?>"><?= h($v['label']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div>
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.2rem">Icon (key, lock, chart, hammer, git, bucket, terminal)</label>
            <input type="text" name="icon" style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text)">
        </div>
        <div style="grid-column:1/-1">
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.2rem">Description</label>
            <input type="text" name="description" style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text)">
        </div>
        <div style="grid-column:1/-1"><button type="submit" class="btn btn-primary btn-sm">Add Tool</button></div>
    </form>
</div>
<?php endif; ?>

<!-- Teleport / SSO Planning -->
<div class="card" style="margin-top:1rem">
    <div class="card-header">SSO & Identity Federation — Roadmap</div>
    <table>
        <tr><th>Component</th><th>Status</th><th>Integration</th></tr>
        <tr><td><strong>Keycloak</strong> — OIDC Provider</td><td><span class="badge badge-running">Running</span></td><td>K8s pod, PostgreSQL backend, AD LDAP federation planned</td></tr>
        <tr><td><strong>Vault</strong> — Secrets & PKI</td><td><span class="badge badge-running">Running</span></td><td>K8s pod, unseal keys in Ansible vault, OIDC auth via Keycloak planned</td></tr>
        <tr><td><strong>Teleport</strong> — Zero Trust Access</td><td><span class="badge badge-warning">Planned</span></td><td>Standalone VM, AD/REALM SSO, SSH certificate authority, K8s access proxy</td></tr>
        <tr><td><strong>AD Federation</strong> — bthlcorp.local</td><td><span class="badge badge-warning">Planned</span></td><td>Keycloak LDAP user federation → Samba AD DC on mc1desktop</td></tr>
        <tr><td><strong>StackSmith SSO</strong></td><td><span class="badge badge-warning">Planned</span></td><td>OIDC login via Keycloak, fall back to internal DB auth</td></tr>
    </table>
    <p style="padding:.5rem 1rem 1rem;color:var(--text-muted);font-size:.82rem">
        <strong>Architecture:</strong> Keycloak becomes the central IdP. Vault trusts Keycloak OIDC tokens. Teleport handles SSH/K8s access with short-lived certs. 
        StackSmith authenticates via Keycloak OIDC with AD as the backing user store. All services get SSO through a single bthlcorp.local identity.
    </p>
</div>

<style>
.tool-card { transition: all .2s; }
.tool-card:hover { border-color: var(--accent); }
.tool-disabled { opacity: .5; }
.grid-3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: .8rem; }
@media (max-width: 1000px) { .grid-3 { grid-template-columns: repeat(2, 1fr); } }
@media (max-width: 600px) { .grid-3 { grid-template-columns: 1fr; } }
</style>

<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

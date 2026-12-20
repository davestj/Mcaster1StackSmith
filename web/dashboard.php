<?php
$page_id = 'dashboard';
$page_title = 'Dashboard';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;

$total_users      = (int)db_scalar("SELECT COUNT(*) FROM users WHERE is_active = 1");
$total_sessions   = (int)db_scalar("SELECT COUNT(*) FROM sessions WHERE expires_at > NOW()");
$total_hosts      = (int)db_scalar("SELECT COUNT(*) FROM docker_hosts WHERE is_active = 1");
$total_clusters   = (int)db_scalar("SELECT COUNT(*) FROM k8s_clusters WHERE is_active = 1");
$total_registries = (int)db_scalar("SELECT COUNT(*) FROM registries WHERE is_active = 1");
$total_creds      = (int)db_scalar("SELECT COUNT(*) FROM credentials");
$total_alerts     = (int)db_scalar("SELECT COUNT(*) FROM alert_rules WHERE is_active = 1");
$recent_audit     = db_rows("SELECT a.*, u.username FROM audit_log a LEFT JOIN users u ON a.user_id = u.id ORDER BY a.created_at DESC LIMIT 10");
?>

<div class="page-header">
    <h1>Dashboard</h1>
    <p>Mcaster1StackSmith — DevSecOps Container & Infrastructure Management</p>
</div>

<!-- ── Stats ── -->
<div class="grid-4" style="margin-bottom:1.5rem">
    <div class="stat-card">
        <div class="label">Docker Hosts</div>
        <div class="value" style="color:var(--accent)"><?= $total_hosts ?></div>
    </div>
    <div class="stat-card">
        <div class="label">K8s Clusters</div>
        <div class="value" style="color:var(--accent2)"><?= $total_clusters ?></div>
    </div>
    <div class="stat-card">
        <div class="label">Registries</div>
        <div class="value" style="color:var(--purple)"><?= $total_registries ?></div>
    </div>
    <div class="stat-card">
        <div class="label">Alert Rules</div>
        <div class="value" style="color:var(--gold)"><?= $total_alerts ?></div>
    </div>
</div>

<div class="grid-4" style="margin-bottom:1.5rem">
    <div class="stat-card">
        <div class="label">Credentials</div>
        <div class="value" style="color:var(--pink)"><?= $total_creds ?></div>
    </div>
    <div class="stat-card">
        <div class="label">Active Users</div>
        <div class="value"><?= $total_users ?></div>
    </div>
    <div class="stat-card">
        <div class="label">Active Sessions</div>
        <div class="value"><?= $total_sessions ?></div>
    </div>
    <div class="stat-card">
        <div class="label">Architecture</div>
        <div class="value" style="font-size:.9rem;color:var(--accent)">Celenite Stack</div>
    </div>
</div>

<!-- ── Observability ── -->
<?php
$obs_services = [
    ['key' => 'grafana_url',      'name' => 'Grafana',      'icon' => '#22c55e', 'desc' => 'Dashboards & Visualization'],
    ['key' => 'prometheus_url',   'name' => 'Prometheus',   'icon' => '#f97316', 'desc' => 'Metrics & Targets'],
    ['key' => 'alertmanager_url', 'name' => 'AlertManager', 'icon' => '#ef4444', 'desc' => 'Alert Routing'],
];
$obs_urls = [];
foreach ($obs_services as $s) {
    $obs_urls[$s['key']] = db_scalar("SELECT setting_value FROM settings WHERE setting_key = ?", [$s['key']]) ?: '';
}
?>
<h3 style="font-size:.88rem;font-weight:700;margin:0 0 .6rem;color:var(--text-primary, #1f2937);display:flex;align-items:center;gap:.4rem">
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>
    Observability
</h3>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:.6rem;margin-bottom:1.5rem">
<?php foreach ($obs_services as $s):
    $url = $obs_urls[$s['key']];
    $configured = !empty($url);
    $online = false;
    if ($configured) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_NOBODY => true, CURLOPT_SSL_VERIFYPEER => false]);
        curl_exec($ch);
        $online = curl_getinfo($ch, CURLINFO_HTTP_CODE) > 0;
        curl_close($ch);
    }
?>
    <div class="stat-card" style="position:relative;border-left:3px solid <?= $configured ? ($online ? $s['icon'] : '#ef4444') : '#64748b' ?>;padding:.8rem 1rem">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.3rem">
            <span style="font-weight:700;font-size:.82rem"><?= h($s['name']) ?></span>
            <span class="badge <?= $configured ? ($online ? 'badge-green' : 'badge-red') : '' ?>" style="font-size:.62rem"><?= $configured ? ($online ? 'Online' : 'Offline') : 'Not configured' ?></span>
        </div>
        <div style="font-size:.7rem;color:var(--text-secondary, #6b7280);margin-bottom:.5rem"><?= h($s['desc']) ?></div>
        <?php if ($configured): ?>
            <a href="<?= h($url) ?>" target="_blank" style="font-size:.72rem;color:<?= h($s['icon']) ?>;text-decoration:none;font-weight:600">Open &rarr;</a>
        <?php else: ?>
            <a href="/settings.php" style="font-size:.72rem;color:var(--text-secondary, #6b7280);text-decoration:none">Configure &rarr;</a>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
</div>

<!-- ── Quick Actions ── -->
<div style="margin-bottom:1.5rem;display:flex;gap:.6rem;flex-wrap:wrap">
    <a href="/containers.php" class="btn btn-primary">Containers</a>
    <a href="/images.php" class="btn btn-ghost">Images</a>
    <a href="/compose.php" class="btn btn-ghost">Compose Stacks</a>
    <a href="/kubernetes.php" class="btn btn-ghost">Kubernetes</a>
    <a href="/credentials.php" class="btn btn-ghost">Credential Vault</a>
    <a href="/audit.php" class="btn btn-ghost">Audit Trail</a>
</div>

<!-- ── Recent Audit Log ── -->
<div class="card">
    <h3 style="margin-bottom:.8rem">Recent Activity</h3>
    <?php if ($recent_audit): ?>
    <table class="data-table">
        <thead><tr><th>Time</th><th>User</th><th>Action</th><th>Target</th></tr></thead>
        <tbody>
        <?php foreach ($recent_audit as $row): ?>
        <tr>
            <td style="white-space:nowrap;font-family:var(--mono);font-size:.75rem"><?= h(date('M j H:i', strtotime($row['created_at']))) ?></td>
            <td><?= h($row['username'] ?? 'system') ?></td>
            <td><span class="badge badge-running"><?= h($row['action']) ?></span></td>
            <td style="color:var(--text-muted)"><?= h(($row['entity_type'] ?? '') . ($row['entity_id'] ? ' #' . $row['entity_id'] : '')) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?>
    <p style="color:var(--text-muted);font-size:.85rem">No activity yet. Start managing containers to see the audit trail.</p>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

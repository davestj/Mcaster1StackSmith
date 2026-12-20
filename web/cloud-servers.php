<?php
$page_id = 'cloud-servers'; $page_title = 'Cloud Servers';

/* ── POST handler MUST run before ANY HTML output ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/config.php';
    require_once __DIR__ . '/app/inc/traits.db.class.php';
    require_once __DIR__ . '/app/inc/auth.php';
    $user = ss_current_user();
    if (!$user) { http_response_code(401); echo json_encode(['error' => 'unauthorized']); exit; }
    require_once __DIR__ . '/app/inc/cloud-agent.php';

    $action = $_POST['action'];

    if ($action === 'onboard') {
        $name     = trim($_POST['name'] ?? '');
        $ip       = trim($_POST['ip'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $provider = trim($_POST['provider'] ?? 'OVH');
        $role     = trim($_POST['role'] ?? '');
        $port     = (int)($_POST['agent_port'] ?? 9590);
        $ssh_user = trim($_POST['ssh_user'] ?? 'dstjohn');

        if ($name && $ip) {
            db_run("INSERT INTO cloud_servers (name, ip, location, provider, role, agent_port, ssh_user, is_active)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 1)
                     ON DUPLICATE KEY UPDATE name=VALUES(name), location=VALUES(location), provider=VALUES(provider),
                     role=VALUES(role), agent_port=VALUES(agent_port), ssh_user=VALUES(ssh_user), is_active=1",
                [$name, $ip, $location, $provider, $role, $port, $ssh_user]);
            audit_log($user['id'], 'cloud.onboard', 'server', $ip, "Onboarded cloud server: $name ($ip)");
        }
    } elseif ($action === 'edit') {
        $id       = (int)($_POST['id'] ?? 0);
        $name     = trim($_POST['name'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $provider = trim($_POST['provider'] ?? '');
        $role     = trim($_POST['role'] ?? '');
        $port     = (int)($_POST['agent_port'] ?? 9590);
        $ssh_user = trim($_POST['ssh_user'] ?? 'dstjohn');
        if ($id > 0 && $name) {
            db_run("UPDATE cloud_servers SET name=?, location=?, provider=?, role=?, agent_port=?, ssh_user=? WHERE id=?",
                [$name, $location, $provider, $role, $port, $ssh_user, $id]);
            audit_log($user['id'], 'cloud.edit', 'server', (string)$id, "Edited cloud server: $name");
        }
    } elseif ($action === 'remove') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $srv = cloudServerById($id);
            db_run("UPDATE cloud_servers SET is_active = 0 WHERE id = ?", [$id]);
            if ($srv) audit_log($user['id'], 'cloud.remove', 'server', (string)$id, "Removed cloud server: {$srv['name']}");
        }
    }
    header('Location: /cloud-servers.php');
    exit;
}

/* ── Normal page render ── */
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/cloud-agent.php';

/* ── Load servers from database ── */
$servers = cloudServers();

/* ── Probe each server via agent ── */
function cloud_probe_server(array $srv): array {
    $data = [
        'online' => false, 'uptime' => '—', 'load' => '—',
        'ram_total' => '—', 'ram_used' => '—', 'ram_pct' => 0,
        'disk_total' => '—', 'disk_used' => '—', 'disk_pct' => 0,
        'kernel' => '—',
    ];
    $agentAddr = $srv['ip'] . ':' . ($srv['agent_port'] ?? 9590);
    $profile = cloudAgent($agentAddr, '/profile');
    if (!$profile) return $data;
    $data['online'] = true;
    $data['uptime'] = $profile['uptime'] ?? '—';
    $data['load']   = $profile['load_1m'] ?? ($profile['load'] ?? '—');
    $data['kernel'] = $profile['kernel'] ?? '—';

    if (isset($profile['ram_total_mb']) && $profile['ram_total_mb'] > 0) {
        $data['ram_total'] = round($profile['ram_total_mb'] / 1024, 1) . 'G';
        $data['ram_used']  = round(($profile['ram_used_mb'] ?? 0) / 1024, 1) . 'G';
        $data['ram_pct']   = round(($profile['ram_used_mb'] ?? 0) / $profile['ram_total_mb'] * 100);
    } elseif (isset($profile['memory']['total_mb'])) {
        $t = $profile['memory']['total_mb'];
        $u = $profile['memory']['used_mb'] ?? 0;
        $data['ram_total'] = round($t / 1024, 1) . 'G';
        $data['ram_used']  = round($u / 1024, 1) . 'G';
        $data['ram_pct']   = $t > 0 ? round($u / $t * 100) : 0;
    }

    if (isset($profile['disk_total_gb'])) {
        $data['disk_total'] = $profile['disk_total_gb'] . 'G';
        $data['disk_used']  = ($profile['disk_used_gb'] ?? 0) . 'G';
        $data['disk_pct']   = (int)($profile['disk_pct'] ?? 0);
    }
    return $data;
}

function cloud_probe_services(array $srv): array {
    $agentAddr = $srv['ip'] . ':' . ($srv['agent_port'] ?? 9590);
    $svc_data = cloudAgent($agentAddr, '/services');
    if (!$svc_data) return [];
    $results = [];
    foreach (($svc_data['services'] ?? []) as $svc) {
        $name = $svc['name'] ?? $svc['unit'] ?? '';
        if ($name) $results[$name] = $svc['status'] ?? $svc['active'] ?? 'unknown';
    }
    return $results;
}

$probes = []; $svc_data = [];
$online_count = 0; $load_sum = 0; $total_ram = 0; $total_disk = 0;
foreach ($servers as $srv) {
    $p = cloud_probe_server($srv);
    $probes[$srv['id']] = $p;
    $sv = cloud_probe_services($srv);
    // Filter to key services only
    $key_svcs = [];
    foreach ($sv as $n => $s) {
        if (preg_match('/nginx|named|postfix|dovecot|rspamd|mariadb|redis|stacksmith|podman|docker|fail2ban|mcaster1/', $n))
            $key_svcs[$n] = $s;
    }
    $svc_data[$srv['id']] = $key_svcs;
    if ($p['online']) { $online_count++; $load_sum += (float)$p['load']; $total_ram += (float)$p['ram_total']; $total_disk += (float)$p['disk_total']; }
}
$avg_load = $online_count > 0 ? round($load_sum / $online_count, 2) : 0;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<div class="page-header">
    <h1>Cloud Servers</h1>
    <p><?= count($servers) ?> server(s) registered — <?= $online_count ?> online</p>
</div>

<div class="grid-4" style="margin-bottom:1rem">
    <div class="stat-card"><div class="stat-value"><?= count($servers) ?></div><div class="stat-label">Servers</div></div>
    <div class="stat-card"><div class="stat-value"><?= $online_count ?>/<?= count($servers) ?></div><div class="stat-label">Online</div></div>
    <div class="stat-card"><div class="stat-value"><?= number_format($total_ram, 0) ?>G</div><div class="stat-label">Total RAM</div></div>
    <div class="stat-card"><div class="stat-value"><?= h((string)$avg_load) ?></div><div class="stat-label">Avg Load</div></div>
</div>

<div style="margin-bottom:1rem">
    <button class="ec2-btn ec2-btn-primary" onclick="openModal('modal-onboard')">
        <svg class="si-btn" viewBox="0 0 16 16"><line x1="8" y1="3" x2="8" y2="13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><line x1="3" y1="8" x2="13" y2="8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
        Onboard Server
    </button>
</div>

<!-- Server cards -->
<div class="grid-2" style="margin-bottom:1.5rem">
<?php foreach ($servers as $srv):
    $p  = $probes[$srv['id']];
    $sv = $svc_data[$srv['id']];
?>
    <div class="card" style="border-left:3px solid <?= $p['online'] ? '#22c55e' : '#ef4444' ?>">
        <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
            <span>
                <span class="badge <?= $p['online'] ? 'badge-green' : 'badge-red' ?>" style="margin-right:.4rem"><?= $p['online'] ? 'Online' : 'Offline' ?></span>
                <strong><?= h($srv['name']) ?></strong>
            </span>
            <span style="font-size:.72rem;color:var(--text-secondary)"><?= h($srv['provider']) ?></span>
        </div>

        <table style="width:100%;font-size:.82rem;margin-bottom:.6rem">
            <tr><td style="width:90px;font-weight:600;color:var(--text-secondary)">IP</td><td><code><?= h($srv['ip']) ?></code>:<code><?= h($srv['agent_port'] ?? '9590') ?></code></td></tr>
            <tr><td style="font-weight:600;color:var(--text-secondary)">Location</td><td><?= h($srv['location']) ?></td></tr>
            <tr><td style="font-weight:600;color:var(--text-secondary)">Role</td><td style="font-size:.78rem"><?= h($srv['role']) ?></td></tr>
            <?php if ($p['online']): ?>
            <tr><td style="font-weight:600;color:var(--text-secondary)">Uptime</td><td><?= h($p['uptime']) ?></td></tr>
            <tr><td style="font-weight:600;color:var(--text-secondary)">Load</td><td><?= h($p['load']) ?></td></tr>
            <tr><td style="font-weight:600;color:var(--text-secondary)">Kernel</td><td><code style="font-size:.75rem"><?= h($p['kernel']) ?></code></td></tr>
            <?php endif; ?>
        </table>

        <?php if ($p['online']): ?>
        <!-- RAM -->
        <div style="margin-bottom:.4rem">
            <div style="display:flex;justify-content:space-between;font-size:.72rem;margin-bottom:.15rem">
                <span style="font-weight:600;color:var(--text-secondary)">RAM</span>
                <span style="color:var(--text-light)"><?= h($p['ram_used']) ?> / <?= h($p['ram_total']) ?></span>
            </div>
            <div style="background:var(--bg-accent);border-radius:4px;height:6px"><div style="height:100%;border-radius:4px;background:<?= $p['ram_pct'] > 85 ? '#ef4444' : ($p['ram_pct'] > 60 ? '#f59e0b' : '#22c55e') ?>;width:<?= $p['ram_pct'] ?>%"></div></div>
        </div>
        <!-- Disk -->
        <div style="margin-bottom:.6rem">
            <div style="display:flex;justify-content:space-between;font-size:.72rem;margin-bottom:.15rem">
                <span style="font-weight:600;color:var(--text-secondary)">Disk</span>
                <span style="color:var(--text-light)"><?= h($p['disk_used']) ?> / <?= h($p['disk_total']) ?></span>
            </div>
            <div style="background:var(--bg-accent);border-radius:4px;height:6px"><div style="height:100%;border-radius:4px;background:<?= $p['disk_pct'] > 85 ? '#ef4444' : ($p['disk_pct'] > 60 ? '#f59e0b' : '#22c55e') ?>;width:<?= $p['disk_pct'] ?>%"></div></div>
        </div>
        <!-- Services -->
        <?php if ($sv): ?>
        <div style="display:flex;gap:.3rem;flex-wrap:wrap;margin-bottom:.6rem">
            <?php foreach ($sv as $sn => $ss): ?>
            <span class="badge <?= $ss === 'active' ? 'badge-green' : 'badge-red' ?>" style="font-size:.65rem"><?= h($sn) ?></span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>

        <!-- Actions -->
        <div style="display:flex;gap:.3rem;flex-wrap:wrap;border-top:1px solid var(--border-light);padding-top:.5rem">
            <a href="/terminal.php?host=<?= urlencode($srv['ip']) ?>" class="ec2-btn ec2-btn-sm">SSH</a>
            <button class="ec2-btn ec2-btn-sm" onclick="editServer(<?= $srv['id'] ?>, '<?= h($srv['name']) ?>', '<?= h($srv['location']) ?>', '<?= h($srv['provider']) ?>', '<?= h($srv['role']) ?>', <?= (int)($srv['agent_port'] ?? 9590) ?>, '<?= h($srv['ssh_user'] ?? 'dstjohn') ?>')">Edit</button>
            <form method="POST" style="display:inline" onsubmit="return confirm('Remove <?= h($srv['name']) ?>?')">
                <input type="hidden" name="action" value="remove">
                <input type="hidden" name="id" value="<?= $srv['id'] ?>">
                <button type="submit" class="ec2-btn ec2-btn-sm ec2-btn-danger">Remove</button>
            </form>
        </div>
    </div>
<?php endforeach; ?>
</div>

<?php if (empty($servers)): ?>
<div class="card" style="text-align:center;padding:3rem;color:var(--text-secondary)">
    <p>No cloud servers registered. Click <strong>Onboard Server</strong> to add your first VPS.</p>
</div>
<?php endif; ?>

<!-- Onboard Modal -->
<div class="ss-modal" id="modal-onboard" style="display:none" onclick="if(event.target===this)closeModal('modal-onboard')">
    <div class="ss-modal-content" style="max-width:560px">
        <div class="ss-modal-header">
            <h2>Onboard Cloud Server</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-onboard')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="onboard">
            <div class="ec2-form-row">
                <label>Server Name <span style="color:var(--red)">*</span></label>
                <input type="text" name="name" class="ec2-input" placeholder="e.g. OVH US-Central" required>
            </div>
            <div class="ec2-form-row">
                <label>IP Address <span style="color:var(--red)">*</span></label>
                <input type="text" name="ip" class="ec2-input" placeholder="e.g. 192.168.1.100" required pattern="[0-9.]+">
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:.6rem">
                <div class="ec2-form-row">
                    <label>Location</label>
                    <input type="text" name="location" class="ec2-input" placeholder="e.g. Dallas, TX">
                </div>
                <div class="ec2-form-row">
                    <label>Provider</label>
                    <input type="text" name="provider" class="ec2-input" value="OVH" placeholder="OVH, AWS, Azure...">
                </div>
            </div>
            <div class="ec2-form-row">
                <label>Role / Description</label>
                <input type="text" name="role" class="ec2-input" placeholder="e.g. Web server, DNS, Mail">
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:.6rem">
                <div class="ec2-form-row">
                    <label>Agent Port</label>
                    <input type="number" name="agent_port" class="ec2-input" value="9590">
                </div>
                <div class="ec2-form-row">
                    <label>SSH User</label>
                    <input type="text" name="ssh_user" class="ec2-input" value="dstjohn">
                </div>
            </div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Onboard Server</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-onboard')">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Modal -->
<div class="ss-modal" id="modal-edit" style="display:none" onclick="if(event.target===this)closeModal('modal-edit')">
    <div class="ss-modal-content" style="max-width:560px">
        <div class="ss-modal-header">
            <h2>Edit Server</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-edit')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="edit-id">
            <div class="ec2-form-row"><label>Name</label><input type="text" name="name" id="edit-name" class="ec2-input" required></div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:.6rem">
                <div class="ec2-form-row"><label>Location</label><input type="text" name="location" id="edit-location" class="ec2-input"></div>
                <div class="ec2-form-row"><label>Provider</label><input type="text" name="provider" id="edit-provider" class="ec2-input"></div>
            </div>
            <div class="ec2-form-row"><label>Role</label><input type="text" name="role" id="edit-role" class="ec2-input"></div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:.6rem">
                <div class="ec2-form-row"><label>Agent Port</label><input type="number" name="agent_port" id="edit-port" class="ec2-input"></div>
                <div class="ec2-form-row"><label>SSH User</label><input type="text" name="ssh_user" id="edit-ssh" class="ec2-input"></div>
            </div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Save</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-edit')">Cancel</button>
            </div>
        </form>
    </div>
</div>

<script>
function openModal(id) { document.getElementById(id).style.display = 'flex'; }
function closeModal(id) { document.getElementById(id).style.display = 'none'; }
function editServer(id, name, location, provider, role, port, ssh) {
    document.getElementById('edit-id').value = id;
    document.getElementById('edit-name').value = name;
    document.getElementById('edit-location').value = location;
    document.getElementById('edit-provider').value = provider;
    document.getElementById('edit-role').value = role;
    document.getElementById('edit-port').value = port;
    document.getElementById('edit-ssh').value = ssh;
    openModal('modal-edit');
}
</script>
</main>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

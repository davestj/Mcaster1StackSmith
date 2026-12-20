<?php
$page_id = 'credentials'; $page_title = 'Credential Vault';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    if ($action === 'create') {
        $name = trim($_POST['name'] ?? '');
        $type = trim($_POST['type'] ?? 'api_key');
        $desc = trim($_POST['description'] ?? '');
        $value = trim($_POST['value'] ?? '');
        $expires = trim($_POST['expires_at'] ?? '') ?: null;

        if ($name && $value) {
            // Encrypt the credential value with AES-256-GCM
            $key = hash('sha256', SS_DB_PASS . SS_DB_NAME, true);
            $iv = random_bytes(12);
            $encrypted = openssl_encrypt($value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            $stored = base64_encode($iv . $tag . $encrypted);

            db_run("INSERT INTO credentials (name, type, description, encrypted_value, created_by, created_at, expires_at)
                     VALUES (?, ?, ?, ?, ?, NOW(), ?)",
                [$name, $type, $desc, $stored, $user['id'], $expires]);
            audit_log($user['id'], 'credential.create', 'credential', $name, "Created $type credential: $name");
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $cred = db_row("SELECT name FROM credentials WHERE id = ?", [$id]);
            db_run("DELETE FROM credentials WHERE id = ?", [$id]);
            if ($cred) audit_log($user['id'], 'credential.delete', 'credential', (string)$id, "Deleted credential: {$cred['name']}");
        }
    } elseif ($action === 'rotate') {
        $id = (int)($_POST['id'] ?? 0);
        $value = trim($_POST['value'] ?? '');
        if ($id > 0 && $value) {
            $key = hash('sha256', SS_DB_PASS . SS_DB_NAME, true);
            $iv = random_bytes(12);
            $encrypted = openssl_encrypt($value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            $stored = base64_encode($iv . $tag . $encrypted);
            db_run("UPDATE credentials SET encrypted_value = ?, rotated_at = NOW() WHERE id = ?", [$stored, $id]);
            $cred = db_row("SELECT name FROM credentials WHERE id = ?", [$id]);
            if ($cred) audit_log($user['id'], 'credential.rotate', 'credential', (string)$id, "Rotated credential: {$cred['name']}");
        }
    }

    header('Location: /credentials.php');
    exit;
}

$creds = db_rows("SELECT c.id, c.name, c.type, c.description, c.created_at, c.rotated_at, c.expires_at, u.username as created_by_name FROM credentials c LEFT JOIN users u ON c.created_by = u.id ORDER BY c.name");
$types = ['api_key' => 'API Key', 'token' => 'Token', 'password' => 'Password', 'certificate' => 'Certificate', 'ssh_key' => 'SSH Key', 'secret' => 'Secret'];
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-security.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header">
    <h1>Credential Vault</h1>
    <p>AES-256-GCM encrypted credential storage — <?= count($creds) ?> credentials stored.</p>
</div>

<div class="grid-4" style="margin-bottom:1rem">
    <div class="stat-card"><div class="stat-value"><?= count($creds) ?></div><div class="stat-label">Credentials</div></div>
    <div class="stat-card"><div class="stat-value"><?= count(array_filter($creds, fn($c) => $c['expires_at'] && strtotime($c['expires_at']) < time())) ?></div><div class="stat-label" style="color:var(--red)">Expired</div></div>
    <div class="stat-card"><div class="stat-value"><?= count(array_filter($creds, fn($c) => $c['expires_at'] && strtotime($c['expires_at']) > time() && strtotime($c['expires_at']) < time()+86400*30)) ?></div><div class="stat-label" style="color:#f59e0b">Expiring Soon</div></div>
    <div class="stat-card"><div class="stat-value">AES-256</div><div class="stat-label">Encryption</div></div>
</div>

<div style="margin-bottom:1rem">
    <button class="ec2-btn ec2-btn-primary" onclick="openModal('modal-create')">
        <svg class="si-btn" viewBox="0 0 16 16"><line x1="8" y1="3" x2="8" y2="13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><line x1="3" y1="8" x2="13" y2="8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
        Add Credential
    </button>
</div>

<?php if ($creds): ?>
<div class="card">
    <div class="card-header">Stored Credentials</div>
    <table>
        <thead><tr><th>Name</th><th>Type</th><th>Description</th><th>Created By</th><th>Rotated</th><th>Expires</th><th style="width:140px">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($creds as $c):
            $expired = $c['expires_at'] && strtotime($c['expires_at']) < time();
            $expiring = $c['expires_at'] && !$expired && strtotime($c['expires_at']) < time()+86400*30;
        ?>
        <tr>
            <td><strong><?= h($c['name']) ?></strong></td>
            <td><span class="badge badge-blue"><?= h(strtoupper($c['type'])) ?></span></td>
            <td style="font-size:.82rem;color:var(--text-secondary)"><?= h($c['description'] ?? '-') ?></td>
            <td><?= h($c['created_by_name'] ?? 'system') ?></td>
            <td style="font-size:.82rem"><?= $c['rotated_at'] ? h(date('M j Y', strtotime($c['rotated_at']))) : '<span style="color:var(--text-light)">Never</span>' ?></td>
            <td style="font-size:.82rem"><?php if ($c['expires_at']): ?>
                <span style="color:<?= $expired ? '#ef4444' : ($expiring ? '#f59e0b' : '#22c55e') ?>"><?= h(date('M j Y', strtotime($c['expires_at']))) ?></span>
            <?php else: ?><span style="color:var(--text-light)">—</span><?php endif; ?></td>
            <td>
                <button class="ec2-btn ec2-btn-sm" onclick="openRotate(<?= $c['id'] ?>, '<?= h($c['name']) ?>')">Rotate</button>
                <form method="POST" style="display:inline" onsubmit="return confirm('Delete credential &quot;<?= h($c['name']) ?>&quot;?')">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= $c['id'] ?>">
                    <button type="submit" class="ec2-btn ec2-btn-sm ec2-btn-danger">Delete</button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php else: ?>
<div class="card" style="text-align:center;padding:3rem;color:var(--text-secondary)">
    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="opacity:.3;margin-bottom:.5rem"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
    <p>No credentials stored. Credentials are encrypted at rest with AES-256-GCM.</p>
</div>
<?php endif; ?>

<!-- Create Modal -->
<div class="ss-modal" id="modal-create" style="display:none" onclick="if(event.target===this)closeModal('modal-create')">
    <div class="ss-modal-content" style="max-width:520px">
        <div class="ss-modal-header">
            <h2>Add Credential</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-create')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="create">
            <div class="ec2-form-row">
                <label>Name <span style="color:var(--red)">*</span></label>
                <input type="text" name="name" class="ec2-input" placeholder="e.g. GitHub Deploy Token" required>
            </div>
            <div class="ec2-form-row">
                <label>Type</label>
                <select name="type" class="ec2-input">
                    <?php foreach ($types as $k => $v): ?>
                    <option value="<?= h($k) ?>"><?= h($v) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="ec2-form-row">
                <label>Description</label>
                <input type="text" name="description" class="ec2-input" placeholder="What this credential is used for">
            </div>
            <div class="ec2-form-row">
                <label>Value / Secret <span style="color:var(--red)">*</span></label>
                <textarea name="value" class="ec2-input" rows="3" placeholder="Paste the secret value here..." required style="font-family:var(--mono);font-size:.82rem"></textarea>
            </div>
            <div class="ec2-form-row">
                <label>Expires</label>
                <input type="date" name="expires_at" class="ec2-input">
            </div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Save Credential</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-create')">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- Rotate Modal -->
<div class="ss-modal" id="modal-rotate" style="display:none" onclick="if(event.target===this)closeModal('modal-rotate')">
    <div class="ss-modal-content" style="max-width:480px">
        <div class="ss-modal-header">
            <h2>Rotate Credential</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-rotate')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="rotate">
            <input type="hidden" name="id" id="rotate-id">
            <p style="font-size:.85rem;color:var(--text-secondary);margin-bottom:.8rem">Rotating: <strong id="rotate-name"></strong></p>
            <div class="ec2-form-row">
                <label>New Value <span style="color:var(--red)">*</span></label>
                <textarea name="value" class="ec2-input" rows="3" required style="font-family:var(--mono);font-size:.82rem" placeholder="Paste the new secret value..."></textarea>
            </div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Rotate</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-rotate')">Cancel</button>
            </div>
        </form>
    </div>
</div>

<script>
function openModal(id) { document.getElementById(id).style.display = 'flex'; }
function closeModal(id) { document.getElementById(id).style.display = 'none'; }
function openRotate(id, name) {
    document.getElementById('rotate-id').value = id;
    document.getElementById('rotate-name').textContent = name;
    openModal('modal-rotate');
}
</script>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

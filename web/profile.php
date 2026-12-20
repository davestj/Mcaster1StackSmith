<?php
$page_id = 'profile'; $page_title = 'User Profile';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'update_profile') {
        $display = trim($_POST['display_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        if ($display && $email) {
            db_run("UPDATE users SET display_name=?, email=? WHERE id=?", [$display, $email, $user['id']]);
            $msg = 'Profile updated.';
            $user = db_row("SELECT * FROM users WHERE id=?", [$user['id']]);
        }
    } elseif ($action === 'change_password') {
        $current = $_POST['current_password'] ?? '';
        $new = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';
        $full = db_row("SELECT password_hash FROM users WHERE id=?", [$user['id']]);
        if (!password_verify($current, $full['password_hash'])) {
            $msg = 'Current password is incorrect.';
        } elseif (strlen($new) < 8) {
            $msg = 'New password must be at least 8 characters.';
        } elseif ($new !== $confirm) {
            $msg = 'Passwords do not match.';
        } else {
            db_run("UPDATE users SET password_hash=? WHERE id=?", [password_hash($new, PASSWORD_BCRYPT), $user['id']]);
            $msg = 'Password changed successfully.';
        }
    }
}
$profile = db_row("SELECT * FROM users WHERE id=?", [$user['id']]);
$sessions = db_rows("SELECT ip_address, user_agent, created_at, expires_at FROM sessions WHERE user_id=? ORDER BY created_at DESC LIMIT 10", [$user['id']]);
?>
<div class="page-header">
    <h1>User Profile</h1>
    <p>Manage your account settings, password, and active sessions.</p>
</div>
<?php if ($msg): ?><div class="alert" style="background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.3);border-radius:8px;padding:.6rem 1rem;margin-bottom:1rem;color:var(--accent);font-size:.85rem"><?= h($msg) ?></div><?php endif; ?>
<div class="grid-2">
    <div class="card">
        <div class="card-header">Profile Details</div>
        <form method="POST" style="padding:1rem">
            <input type="hidden" name="action" value="update_profile">
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.3rem">Username</label>
            <input type="text" value="<?= h($profile['username']) ?>" disabled style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text-muted);margin-bottom:1rem">
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.3rem">Display Name</label>
            <input type="text" name="display_name" value="<?= h($profile['display_name'] ?? '') ?>" style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text);margin-bottom:1rem">
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.3rem">Email</label>
            <input type="email" name="email" value="<?= h($profile['email'] ?? '') ?>" style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text);margin-bottom:1rem">
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.3rem">Role</label>
            <input type="text" value="<?= h($profile['role']) ?>" disabled style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--accent);margin-bottom:1rem">
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.3rem">Last Login</label>
            <input type="text" value="<?= h($profile['last_login'] ?? 'Never') ?>" disabled style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text-muted);margin-bottom:1rem">
            <button type="submit" class="btn btn-primary" style="width:100%">Save Profile</button>
        </form>
    </div>
    <div class="card">
        <div class="card-header">Change Password</div>
        <form method="POST" style="padding:1rem">
            <input type="hidden" name="action" value="change_password">
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.3rem">Current Password</label>
            <input type="password" name="current_password" required style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text);margin-bottom:1rem">
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.3rem">New Password</label>
            <input type="password" name="new_password" required minlength="8" style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text);margin-bottom:1rem">
            <label style="display:block;font-size:.78rem;color:var(--text-muted);margin-bottom:.3rem">Confirm New Password</label>
            <input type="password" name="confirm_password" required style="width:100%;padding:.5rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--text);margin-bottom:1rem">
            <button type="submit" class="btn btn-primary" style="width:100%">Change Password</button>
        </form>
    </div>
</div>
<div class="card" style="margin-top:1rem">
    <div class="card-header">Recent Sessions</div>
    <table>
        <tr><th>IP Address</th><th>User Agent</th><th>Created</th><th>Expires</th></tr>
        <?php foreach ($sessions as $s): ?>
        <tr>
            <td><code><?= h($s['ip_address']) ?></code></td>
            <td style="max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:.78em"><?= h($s['user_agent']) ?></td>
            <td><?= h($s['created_at']) ?></td>
            <td><?= h($s['expires_at']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

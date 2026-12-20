<?php
/**
 * users.php — StackSmith internal user management (the `users` table = who logs
 * into StackSmith itself; distinct from AD users, which live in IAM/samba-tool).
 * Full CRUD, admin-gated, with self-lockout + last-admin protection.
 */

/* ── AJAX write handler — MUST run before header.php (JSON only) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/config.php';
    require_once __DIR__ . '/app/inc/traits.db.class.php';
    require_once __DIR__ . '/app/inc/auth.php';
    header('Content-Type: application/json');
    $me = ss_current_user();
    if (!$me) { http_response_code(401); echo json_encode(['error' => 'unauthorized']); exit; }
    if (($me['role'] ?? '') !== 'admin') { http_response_code(403); echo json_encode(['error' => 'admin role required to manage users']); exit; }
    $myUid = (int) ($me['user_id'] ?? 0);   // sessions.user_id — NOT $me['id'] (that is the session PK)

    $a = $_POST['action'];
    $roles = ['admin', 'operator', 'viewer'];
    $err = fn($m) => print(json_encode(['error' => $m]));
    try {
        if ($a === 'create') {
            $username = trim($_POST['username'] ?? '');
            $email    = trim($_POST['email'] ?? '');
            $dn       = trim($_POST['display_name'] ?? '');
            $role     = in_array($_POST['role'] ?? '', $roles, true) ? $_POST['role'] : 'viewer';
            $pw       = (string) ($_POST['password'] ?? '');
            if (!preg_match('/^[A-Za-z0-9._-]{2,50}$/', $username)) { $err('invalid username'); exit; }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $err('invalid email'); exit; }
            if (strlen($pw) < 8) { $err('password must be at least 8 characters'); exit; }
            db_run("INSERT INTO users (username,email,password_hash,display_name,role,is_active,force_password_change) VALUES (?,?,?,?,?,1,1)",
                [$username, $email, password_hash($pw, PASSWORD_BCRYPT), $dn ?: $username, $role]);
            echo json_encode(['ok' => true, 'output' => "created user {$username}"]); exit;
        }
        if ($a === 'update') {
            $id    = (int) ($_POST['id'] ?? 0);
            $email = trim($_POST['email'] ?? '');
            $dn    = trim($_POST['display_name'] ?? '');
            $role  = in_array($_POST['role'] ?? '', $roles, true) ? $_POST['role'] : 'viewer';
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $err('invalid email'); exit; }
            // don't let the last active admin demote themselves out of admin
            if ($id === $myUid && $role !== 'admin') {
                $admins = (int) db_scalar("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1");
                if ($admins <= 1) { $err("you are the last active admin — can't remove your own admin role"); exit; }
            }
            db_run("UPDATE users SET email=?, display_name=?, role=? WHERE id=?", [$email, $dn, $role, $id]);
            echo json_encode(['ok' => true, 'output' => 'updated']); exit;
        }
        if ($a === 'toggle') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id === $myUid) { $err("can't disable your own account"); exit; }
            $t = db_row("SELECT role, is_active FROM users WHERE id=?", [$id]);
            if ($t && $t['role'] === 'admin' && $t['is_active']) {
                $admins = (int) db_scalar("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1");
                if ($admins <= 1) { $err("can't disable the last active admin"); exit; }
            }
            db_run("UPDATE users SET is_active = 1 - is_active WHERE id=?", [$id]);
            echo json_encode(['ok' => true, 'output' => 'toggled']); exit;
        }
        if ($a === 'reset-password') {
            $id = (int) ($_POST['id'] ?? 0);
            $pw = (string) ($_POST['password'] ?? '');
            if (strlen($pw) < 8) { $err('password must be at least 8 characters'); exit; }
            db_run("UPDATE users SET password_hash=?, force_password_change=1 WHERE id=?", [password_hash($pw, PASSWORD_BCRYPT), $id]);
            echo json_encode(['ok' => true, 'output' => 'password reset']); exit;
        }
        if ($a === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id === $myUid) { $err("can't delete your own account"); exit; }
            $t = db_row("SELECT role, is_active FROM users WHERE id=?", [$id]);
            if ($t && $t['role'] === 'admin' && $t['is_active']) {
                $admins = (int) db_scalar("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1");
                if ($admins <= 1) { $err("can't delete the last active admin"); exit; }
            }
            db_run("DELETE FROM users WHERE id=?", [$id]);
            echo json_encode(['ok' => true, 'output' => 'deleted']); exit;
        }
        $err('unknown action'); exit;
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        if (stripos($msg, 'Duplicate') !== false) $msg = 'username or email already exists';
        echo json_encode(['error' => $msg]); exit;
    }
}

$page_id = 'users'; $page_title = 'User Management';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
$isAdmin = ($user['role'] ?? '') === 'admin';
$myUid   = (int) ($user['user_id'] ?? 0);
$users = db_rows("SELECT id, username, email, display_name, role, is_active, last_login, created_at FROM users ORDER BY role, username");
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1200px;margin:0 auto">
<div class="page-header" style="display:flex;justify-content:space-between;align-items:center">
  <div><h1>User Management</h1><p>StackSmith internal accounts — <?= count($users) ?> user<?= count($users) === 1 ? '' : 's' ?><?= $isAdmin ? '' : ' · read-only (admin role required to manage)' ?></p></div>
  <?php if ($isAdmin): ?><button class="btn btn-primary btn-sm" onclick="openCreate()">+ Add User</button><?php endif; ?>
</div>

<div class="card"><div class="card-header">Users</div>
<div class="ec2-grid-container">
<table class="ec2-grid" style="width:100%">
<thead><tr><th>Username</th><th>Display Name</th><th>Email</th><th>Role</th><th>Status</th><th>Last Login</th><?php if ($isAdmin): ?><th>Actions</th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($users as $u): $rc = $u['role']==='admin'?'badge-purple':($u['role']==='operator'?'badge-blue':'badge-gray'); ?>
<tr data-id="<?= (int)$u['id'] ?>">
  <td><strong><?= h($u['username']) ?></strong><?= (int)$u['id']===$myUid?' <span style="font-size:.66rem;color:var(--text-light)">(you)</span>':'' ?></td>
  <td><?= h($u['display_name'] ?? '') ?></td>
  <td style="font-size:.82rem"><?= h($u['email']) ?></td>
  <td><span class="badge <?= $rc ?>"><?= h($u['role']) ?></span></td>
  <td><span class="badge <?= $u['is_active']?'badge-green':'badge-red' ?>"><?= $u['is_active']?'Active':'Disabled' ?></span></td>
  <td style="font-size:.78rem"><?= h($u['last_login'] ?? 'Never') ?></td>
  <?php if ($isAdmin): ?><td style="white-space:nowrap">
    <button class="btn btn-xs btn-ghost" onclick='editUser(<?= json_encode($u) ?>)'>edit</button>
    <button class="btn btn-xs btn-ghost" onclick="resetPw(<?= (int)$u['id'] ?>,'<?= h($u['username']) ?>')">reset&nbsp;pw</button>
    <button class="btn btn-xs btn-ghost" onclick="toggleUser(<?= (int)$u['id'] ?>)"><?= $u['is_active']?'disable':'enable' ?></button>
    <button class="btn btn-xs" style="color:var(--red)" onclick="delUser(<?= (int)$u['id'] ?>,'<?= h($u['username']) ?>')">del</button>
  </td><?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody></table></div></div>
<div id="u-msg" style="margin-top:.6rem;font-size:.85rem"></div>
</main>

<?php if ($isAdmin): ?>
<div id="u-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:1000;align-items:center;justify-content:center" onclick="if(event.target===this)close_()">
  <form class="card" style="max-width:440px;width:92%;padding:1.2rem" onsubmit="event.preventDefault();submitUser()">
    <h3 id="u-title" style="margin:0 0 .8rem">Add User</h3>
    <input type="hidden" id="f-id">
    <label class="ec2-lbl">Username</label><input id="f-username" class="ec2-input" style="width:100%;margin-bottom:.5rem">
    <label class="ec2-lbl">Display Name</label><input id="f-dn" class="ec2-input" style="width:100%;margin-bottom:.5rem">
    <label class="ec2-lbl">Email</label><input id="f-email" type="email" class="ec2-input" style="width:100%;margin-bottom:.5rem">
    <label class="ec2-lbl">Role</label><select id="f-role" class="ec2-input" style="width:100%;margin-bottom:.5rem"><option value="viewer">viewer</option><option value="operator">operator</option><option value="admin">admin</option></select>
    <div id="f-pw-wrap"><label class="ec2-lbl">Password (min 8)</label><input id="f-pw" type="password" class="ec2-input" style="width:100%;margin-bottom:.5rem"></div>
    <div style="display:flex;gap:.5rem;margin-top:.6rem"><button type="submit" class="btn btn-primary btn-sm">Save</button><button type="button" class="btn btn-sm btn-ghost" onclick="close_()">Cancel</button></div>
  </form>
</div>
<script>
function P(body){ const f=new URLSearchParams(body); return fetch('users.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:f}).then(r=>r.json()); }
function msg(t,e){ const m=document.getElementById('u-msg'); m.textContent=t; m.style.color=e?'var(--red)':'var(--dnas-green)'; }
function close_(){ document.getElementById('u-modal').style.display='none'; }
function openCreate(){ document.getElementById('u-title').textContent='Add User'; document.getElementById('f-id').value=''; ['f-username','f-dn','f-email','f-pw'].forEach(i=>document.getElementById(i).value=''); document.getElementById('f-username').disabled=false; document.getElementById('f-pw-wrap').style.display=''; document.getElementById('u-modal').style.display='flex'; }
function editUser(u){ document.getElementById('u-title').textContent='Edit '+u.username; document.getElementById('f-id').value=u.id; document.getElementById('f-username').value=u.username; document.getElementById('f-username').disabled=true; document.getElementById('f-dn').value=u.display_name||''; document.getElementById('f-email').value=u.email; document.getElementById('f-role').value=u.role; document.getElementById('f-pw-wrap').style.display='none'; document.getElementById('u-modal').style.display='flex'; }
function submitUser(){ const id=document.getElementById('f-id').value;
  const body={action:id?'update':'create',id:id,username:document.getElementById('f-username').value,display_name:document.getElementById('f-dn').value,email:document.getElementById('f-email').value,role:document.getElementById('f-role').value,password:document.getElementById('f-pw').value};
  P(body).then(r=>{ if(r.error){msg(r.error,true);} else {close_(); msg(r.output||'saved'); setTimeout(()=>location.reload(),600);} }); }
function resetPw(id,name){ const pw=prompt('New password for '+name+' (min 8):'); if(!pw) return; P({action:'reset-password',id:id,password:pw}).then(r=>msg(r.error||('password reset for '+name), !!r.error)); }
function toggleUser(id){ P({action:'toggle',id:id}).then(r=>{ if(r.error)msg(r.error,true); else location.reload(); }); }
function delUser(id,name){ if(!confirm('Delete user '+name+'?')) return; P({action:'delete',id:id}).then(r=>{ if(r.error)msg(r.error,true); else location.reload(); }); }
</script>
<?php endif; ?>
<style>.ec2-lbl{font-size:.7rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.03em;display:block;margin-bottom:2px}.ec2-input{padding:.5rem;border:1px solid var(--border-light);border-radius:6px;font-size:.85rem}</style>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

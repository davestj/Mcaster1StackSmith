<?php
require_once __DIR__ . '/app/inc/config.php';
require_once __DIR__ . '/app/inc/traits.db.class.php';

// Handle login POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $user = db_row("SELECT id, username, password_hash, role, is_active FROM users WHERE username = ? AND is_active = 1", [$username]);

    $valid = false;
    if ($user && password_verify($password, $user['password_hash'])) {
        $valid = true;
    } elseif ($username === SS_MASTER_USER && $password === SS_MASTER_PASS) {
        // Bootstrap master admin
        $user = db_row("SELECT id, username, role FROM users WHERE username = ?", [SS_MASTER_USER]);
        if ($user) $valid = true;
    }

    if ($valid && $user) {
        $token = bin2hex(random_bytes(64));
        db_run("INSERT INTO sessions (user_id, token, ip_address, user_agent, expires_at) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))",
            [$user['id'], $token, $_SERVER['REMOTE_ADDR'] ?? '', substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500), SS_SESSION_TTL]);
        db_run("UPDATE users SET last_login = NOW() WHERE id = ?", [$user['id']]);

        setcookie(SS_SESSION_COOKIE, $token, [
            'expires'  => time() + SS_SESSION_TTL,
            'path'     => '/',
            'secure'   => true,
            'httponly'  => true,
            'samesite' => 'Lax',
        ]);

        header('Location: /dashboard.php');
        return;
    }

    $error = 'Invalid username or password.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Login — Mcaster1StackSmith</title>
<meta name="robots" content="noindex, nofollow">
<link rel="icon" href="/static/favicon.svg" type="image/svg+xml">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Inter',sans-serif;background:#000;color:#e2e8f0;display:flex;align-items:center;justify-content:center;min-height:100vh}
.login-box{background:#0f0f24;border:1px solid #1c1c42;border-radius:14px;padding:2.5rem;width:100%;max-width:380px}
.login-box h1{font-size:1.2rem;font-weight:700;margin-bottom:.3rem;background:linear-gradient(135deg,#10b981,#06b6d4);-webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text}
.login-box p{font-size:.82rem;color:#64748b;margin-bottom:1.5rem}
.login-box label{display:block;font-size:.78rem;font-weight:600;color:#94a3b8;margin-bottom:.3rem;text-transform:uppercase;letter-spacing:.05em}
.login-box input{width:100%;padding:.6rem .8rem;background:#070714;border:1px solid #1c1c42;border-radius:6px;color:#e2e8f0;font-size:.88rem;margin-bottom:1rem;outline:none;transition:border-color .2s}
.login-box input:focus{border-color:#10b981}
.login-box button{width:100%;padding:.65rem;background:#10b981;color:#000;border:none;border-radius:6px;font-size:.88rem;font-weight:700;cursor:pointer;transition:background .2s}
.login-box button:hover{background:#0ea572}
.error{background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.3);border-radius:6px;padding:.5rem .8rem;font-size:.82rem;color:#ef4444;margin-bottom:1rem}
.version{text-align:center;margin-top:1rem;font-size:.72rem;color:#64748b}
</style>
</head>
<body>
<div class="login-box">
    <h1>Mcaster1StackSmith</h1>
    <p>DevSecOps Container Management</p>
    <?php if (!empty($error)): ?><div class="error"><?= h($error) ?></div><?php endif; ?>
    <form method="POST">
        <label>Username</label>
        <input type="text" name="username" autocomplete="username" autofocus required>
        <label>Password</label>
        <input type="password" name="password" autocomplete="current-password" required>
        <button type="submit">Sign In</button>
    </form>
        <div style="text-align:center;margin:1rem 0 .5rem;color:var(--text-light);font-size:.78rem">— or —</div>
        <a href="/api/auth/v1/?action=oidc_login" class="btn" style="width:100%;text-align:center;background:linear-gradient(135deg,#0d2342,#1565c0);color:white;padding:.65rem;border-radius:6px;font-weight:700;font-size:.88rem;display:block">Sign in with BTHLCorp SSO</a>

    <div class="version">v<?= h(SS_APP_VERSION) ?> &bull; Celenite Stack</div>
</div>
</body>
</html>

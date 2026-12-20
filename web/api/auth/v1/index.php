<?php
require_once __DIR__ . '/../../../app/inc/config.php';
require_once __DIR__ . '/../../../app/inc/traits.db.class.php';
require_once __DIR__ . '/../../../app/inc/auth.php';

$action = $_GET['action'] ?? '';

// OIDC Config
$oidc_provider = 'http://10.3.3.4:30808/realms/bthlcorp';
$oidc_client_id = 'stacksmith';
$oidc_client_secret = 'stacksmith-bthlcorp-2026';
$oidc_redirect_uri = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'stacksmith.mcaster1.local:9580') . '/api/auth.php?action=oidc_callback';

if ($action === 'logout') {
    $token = $_COOKIE[SS_SESSION_COOKIE] ?? '';
    if ($token) db_run("DELETE FROM sessions WHERE token = ?", [$token]);
    setcookie(SS_SESSION_COOKIE, '', ['expires'=>time()-3600,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
    header('Location: /login.php');
    return;
}

if ($action === 'whoami') {
    header('Content-Type: application/json');
    $user = ss_current_user();
    if (!$user) { echo json_encode(['ok'=>false,'error'=>'Not authenticated']); return; }
    echo json_encode(['ok'=>true,'username'=>$user['username'],'role'=>$user['role'],'email'=>$user['email']]);
    return;
}

// OIDC: Redirect to Keycloak
if ($action === 'oidc_login') {
    $state = bin2hex(random_bytes(16));
    $_SESSION['oidc_state'] = $state;
    session_start(); $_SESSION['oidc_state'] = $state; session_write_close();
    $auth_url = $oidc_provider . '/protocol/openid-connect/auth?' . http_build_query([
        'client_id' => $oidc_client_id,
        'redirect_uri' => $oidc_redirect_uri,
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
    ]);
    header('Location: ' . $auth_url);
    return;
}

// OIDC: Callback from Keycloak
if ($action === 'oidc_callback') {
    $code = $_GET['code'] ?? '';
    if (!$code) { header('Location: /login.php?error=oidc_no_code'); return; }

    // Exchange code for tokens
    $token_url = $oidc_provider . '/protocol/openid-connect/token';
    $ch = curl_init($token_url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $oidc_redirect_uri,
            'client_id' => $oidc_client_id,
            'client_secret' => $oidc_client_secret,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) { header('Location: /login.php?error=oidc_token_fail'); return; }

    $tokens = json_decode($response, true);
    $access_token = $tokens['access_token'] ?? '';
    if (!$access_token) { header('Location: /login.php?error=oidc_no_token'); return; }

    // Get user info
    $ch = curl_init($oidc_provider . '/protocol/openid-connect/userinfo');
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ["Authorization: Bearer $access_token"],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $userinfo = json_decode(curl_exec($ch), true);
    curl_close($ch);

    $username = $userinfo['preferred_username'] ?? '';
    $email = $userinfo['email'] ?? '';
    $name = $userinfo['name'] ?? $username;

    if (!$username) { header('Location: /login.php?error=oidc_no_user'); return; }

    // Upsert user in StackSmith DB
    $existing = db_row("SELECT id, role FROM users WHERE username = ?", [$username]);
    if (!$existing) {
        // Auto-create from OIDC
        $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT); // random password, they use OIDC
        db_run("INSERT INTO users (username, email, password_hash, display_name, role, is_active, force_password_change) VALUES (?, ?, ?, ?, 'operator', 1, 0)",
            [$username, $email, $hash, $name]);
        $existing = db_row("SELECT id, role FROM users WHERE username = ?", [$username]);
    } else {
        // Update email/name from OIDC
        db_run("UPDATE users SET email = COALESCE(NULLIF(?, ''), email), display_name = COALESCE(NULLIF(?, ''), display_name) WHERE username = ?",
            [$email, $name, $username]);
    }

    // Create session
    $session_token = bin2hex(random_bytes(64));
    db_run("INSERT INTO sessions (user_id, token, ip_address, user_agent, expires_at) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))",
        [$existing['id'], $session_token, $_SERVER['REMOTE_ADDR'] ?? '', substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500), SS_SESSION_TTL]);
    db_run("UPDATE users SET last_login = NOW() WHERE id = ?", [$existing['id']]);

    setcookie(SS_SESSION_COOKIE, $session_token, [
        'expires' => time() + SS_SESSION_TTL,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    // Audit
    audit_log($existing['id'], 'auth.oidc_login', 'user', $username, "OIDC login via Keycloak bthlcorp realm");

    header('Location: /dashboard.php');
    return;
}

header('Content-Type: application/json');
echo json_encode(['ok'=>false,'error'=>'Unknown action']);

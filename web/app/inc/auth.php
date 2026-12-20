<?php
/**
 * auth.php — Session validation for Mcaster1StackSmith
 */

function ss_current_user(): ?array {
    $token = $_COOKIE[SS_SESSION_COOKIE] ?? $_SERVER['HTTP_X_API_TOKEN'] ?? null;
    if (!$token) return null;

    $session = db_row("SELECT s.*, u.username, u.email, u.display_name, u.role, u.is_active
        FROM sessions s, users u
        WHERE s.token = ? AND s.user_id = u.id AND s.expires_at > NOW() AND u.is_active = 1",
        [$token]);

    return $session ?: null;
}

function ss_require_auth(): array {
    $user = ss_current_user();
    if (!$user) {
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
            return [];
        }
        if (!headers_sent()) {
            header('Location: /login.php');
        } else {
            echo '<script>window.location.href="/login.php";</script>';
            echo '<meta http-equiv="refresh" content="0;url=/login.php">';
        }
        return [];
    }
    return $user;
}

function ss_require_admin(): array {
    $user = ss_require_auth();
    if (!$user) return [];
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Admin required']);
        return [];
    }
    return $user;
}

function ss_is_authed(): bool {
    return ss_current_user() !== null;
}

function ss_is_admin(): bool {
    $u = ss_current_user();
    return $u && $u['role'] === 'admin';
}

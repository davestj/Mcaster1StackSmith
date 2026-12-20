<?php
/**
 * Shared mail-agent helper for MC1 Mail (homelab) pages.
 * Talks to the mc1-mail StackSmith agent on https://10.3.3.30:9590.
 *
 * Used by: mail.php, mail-domains.php, mail-mailboxes.php, mail-aliases.php,
 *          mail-relay.php, mail-spam.php, mail-queue.php, mail-logs.php
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/traits.db.class.php';

if (!function_exists('mailAgent')) {
    function mailAgent(string $path, string $method = 'GET', ?array $body = null) {
        static $host = null, $token = null;
        if ($host === null) {
            $host = db_scalar("SELECT ip FROM infrastructure_hosts WHERE name = 'mc1-mail' AND is_active = 1") ?: '10.3.3.30';
            $token = trim(@file_get_contents('/opt/stacksmith/agent-token') ?: '');
        }
        $url = "https://$host:9590/" . ltrim($path, '/');
        $ch  = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ["X-Agent-Token: $token", "Content-Type: application/json"],
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ];
        if ($method !== 'GET') {
            $opts[CURLOPT_CUSTOMREQUEST] = $method;
            if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        curl_close($ch);
        return $resp ? json_decode($resp, true) : null;
    }
}

if (!function_exists('mailRequireAuthAjax')) {
    function mailRequireAuthAjax(): array {
        require_once __DIR__ . '/auth.php';
        $user = ss_current_user();
        if (!$user) {
            http_response_code(401);
            echo json_encode(['error' => 'unauthorized']);
            exit;
        }
        return $user;
    }
}

if (!function_exists('mailSubNav')) {
    function mailSubNav(string $current): string {
        $items = [
            'mail'           => 'Overview',
            'mail-domains'   => 'Domains',
            'mail-mailboxes' => 'Mailboxes',
            'mail-aliases'   => 'Aliases',
            'mail-fetch'     => 'Fetch / IMAP Sync',
            'mail-relay'     => 'Relay & Transport',
            'mail-spam'      => 'Spam (Rspamd)',
            'mail-queue'     => 'Queue',
            'mail-logs'      => 'Logs',
        ];
        $h = '<div class="mail-subnav">';
        foreach ($items as $page => $label) {
            $cls = $page === $current ? 'mail-subnav-link active' : 'mail-subnav-link';
            $h .= '<a class="' . $cls . '" href="/' . $page . '.php">' . htmlspecialchars($label) . '</a>';
        }
        $h .= '</div>';
        $h .= '<style>
            .mail-subnav { display:flex; gap:.25rem; flex-wrap:wrap; padding:.4rem .5rem; margin-bottom:1rem; background:var(--bg-accent,#f8fafc); border:1px solid var(--border-light,#e2e8f0); border-radius:8px; }
            .mail-subnav-link { padding:.4rem .8rem; font-size:.82rem; color:var(--text-secondary,#64748b); text-decoration:none; border-radius:6px; }
            .mail-subnav-link:hover { background:rgba(45,212,191,.08); color:var(--text-primary,#0f172a); }
            .mail-subnav-link.active { background:linear-gradient(135deg,#2dd4bf,#0d9488); color:#fff; font-weight:600; }
        </style>';
        return $h;
    }
}

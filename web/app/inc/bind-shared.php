<?php
/**
 * Shared helpers for BIND9 management pages.
 *
 * Per feedback_ajax_json_only.md, every BIND page that exposes an AJAX
 * surface MUST `require_once` this file and run bind_handle_ajax() BEFORE
 * /app/inc/header.php so that JSON output is never tainted with the HTML
 * shell. Each page passes its own dispatch table.
 *
 * Per feedback_never_decide_infra_alone.md and the project CLAUDE.md, the
 * agent uplink (cloudAgent on us-west) is the ONLY privilege boundary —
 * PHP never shells out and every file path lands at the agent under the
 * /etc/bind/ allow-list.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/traits.db.class.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/cloud-agent.php';

/**
 * Allow-list root for any file edited via the bind/file endpoint. Anything
 * outside this prefix is rejected before the agent is even contacted.
 */
const BIND_PATH_PREFIX = '/etc/bind/';

/**
 * Validate that a path is rooted at /etc/bind/ and contains no traversal
 * sequences. Returns the canonical-ish path on success or null on failure.
 */
function bind_validate_path(string $p): ?string {
    $p = trim($p);
    if ($p === '') return null;
    if (str_contains($p, "\0")) return null;
    if (str_contains($p, '..')) return null;
    if (!str_starts_with($p, BIND_PATH_PREFIX)) return null;
    // Reject shell metacharacters even though we never exec.
    if (preg_match('/[;|`$<>\s\'"]/', $p)) return null;
    return $p;
}

/**
 * Validate a zone name — letters, digits, dots, dashes only, with at least
 * one dot, no leading dot.
 */
function bind_validate_zone(string $z): ?string {
    $z = strtolower(trim($z));
    if ($z === '') return null;
    if (!preg_match('/^[a-z0-9][a-z0-9.\-]+\.[a-z]{2,}$/', $z)) return null;
    if (str_contains($z, '..')) return null;
    return $z;
}

/**
 * POST a JSON body to either NS via the public agent and return the parsed
 * response. Defaults to us-west (ns0) since the primary owns all zones.
 */
function bind_agent(string $path, string $method = 'GET', ?array $body = null, string $server = 'us-west'): ?array {
    return cloudAgent($server, $path, $method, $body);
}

/**
 * Standard JSON write helper — ensures we never leak HTML into AJAX paths
 * (per feedback_ajax_json_only.md).
 */
function bind_json(array $data): void {
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    echo json_encode($data);
}

/**
 * Common AJAX entry point. Any BIND page calls this with its own dispatch
 * table BEFORE header.php. The dispatch table maps action => callable that
 * returns array.
 *
 * @param array<string, callable> $dispatch
 */
function bind_handle_ajax(array $dispatch): void {
    if (!isset($_POST['ajax_action'])) return;

    $user = ss_current_user();
    if (!$user) {
        http_response_code(401);
        bind_json(['ok' => false, 'error' => 'unauthorized']);
        exit;
    }

    $action = $_POST['ajax_action'];
    if (!isset($dispatch[$action])) {
        bind_json(['ok' => false, 'error' => 'unknown action: ' . $action]);
        exit;
    }

    try {
        $resp = $dispatch[$action]($_POST, $user);
        if (!is_array($resp)) $resp = ['ok' => true];
        if (!array_key_exists('ok', $resp)) $resp = ['ok' => true] + $resp;
        bind_json($resp);
    } catch (\Throwable $e) {
        bind_json(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

/**
 * Render the standard BIND page header card with a 3D-style glyph + title +
 * description. Used by every BIND page so scaffolds match the cloud-dns hub.
 */
function bind_page_header(string $title, string $description, string $iconSvg = ''): void {
    $h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    if ($iconSvg === '') $iconSvg = bind_icon_default();
    echo '<div class="page-header" style="display:flex;align-items:center;gap:1rem;margin-bottom:1rem">';
    echo '<div style="flex:0 0 auto">' . $iconSvg . '</div>';
    echo '<div style="flex:1"><h1 style="margin:0">' . $h($title) . '</h1>';
    echo '<p style="margin:.25rem 0 0;color:var(--text-secondary);font-size:.85rem">' . $h($description) . '</p></div>';
    echo '</div>';
}

/**
 * Default 3D-style DNS glyph used by the BIND hub cards and page headers.
 */
function bind_icon_default(): string {
    return <<<SVG
<svg width="46" height="46" viewBox="0 0 48 48" aria-hidden="true">
  <defs>
    <linearGradient id="bndDflt" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0" stop-color="#60a5fa"/>
      <stop offset="1" stop-color="#1d4ed8"/>
    </linearGradient>
    <radialGradient id="bndDfltC" cx=".35" cy=".35" r=".75">
      <stop offset="0" stop-color="#dbeafe"/>
      <stop offset="1" stop-color="#1e3a8a"/>
    </radialGradient>
  </defs>
  <circle cx="24" cy="24" r="20" fill="url(#bndDfltC)" opacity=".15"/>
  <circle cx="24" cy="24" r="18" fill="none" stroke="url(#bndDflt)" stroke-width="2"/>
  <ellipse cx="24" cy="24" rx="8" ry="18" fill="none" stroke="url(#bndDflt)" stroke-width="1.5"/>
  <line x1="6" y1="24" x2="42" y2="24" stroke="url(#bndDflt)" stroke-width="1.5"/>
  <line x1="6" y1="16" x2="42" y2="16" stroke="url(#bndDflt)" stroke-width="1" opacity=".55"/>
  <line x1="6" y1="32" x2="42" y2="32" stroke="url(#bndDflt)" stroke-width="1" opacity=".55"/>
</svg>
SVG;
}

/**
 * Inline SVG icon set. One small 3D-style glyph per BIND page card so the
 * hub at /cloud-dns.php has visual variety. Heavy enough to read at 64px.
 *
 * @return array<string, string>
 */
function bind_icon_set(): array {
    $grad = function (string $id, string $a, string $b): string {
        return "<defs><linearGradient id=\"$id\" x1=\"0\" y1=\"0\" x2=\"1\" y2=\"1\"><stop offset=\"0\" stop-color=\"$a\"/><stop offset=\"1\" stop-color=\"$b\"/></linearGradient></defs>";
    };

    return [
        // Zones list — globe with longitudes
        'zones' => '<svg width="64" height="64" viewBox="0 0 64 64">' .
            $grad('icZ', '#60a5fa', '#1d4ed8') .
            '<circle cx="32" cy="32" r="26" fill="none" stroke="url(#icZ)" stroke-width="2.5"/>' .
            '<ellipse cx="32" cy="32" rx="11" ry="26" fill="none" stroke="url(#icZ)" stroke-width="1.8"/>' .
            '<line x1="6" y1="32" x2="58" y2="32" stroke="url(#icZ)" stroke-width="1.8"/>' .
            '<line x1="9" y1="20" x2="55" y2="20" stroke="url(#icZ)" stroke-width="1.2" opacity=".55"/>' .
            '<line x1="9" y1="44" x2="55" y2="44" stroke="url(#icZ)" stroke-width="1.2" opacity=".55"/>' .
            '</svg>',

        // Zone editor — document with pen
        'editor' => '<svg width="64" height="64" viewBox="0 0 64 64">' .
            $grad('icE', '#34d399', '#047857') .
            '<rect x="12" y="8" width="34" height="44" rx="3" fill="none" stroke="url(#icE)" stroke-width="2.4"/>' .
            '<line x1="18" y1="20" x2="40" y2="20" stroke="url(#icE)" stroke-width="2"/>' .
            '<line x1="18" y1="28" x2="40" y2="28" stroke="url(#icE)" stroke-width="2"/>' .
            '<line x1="18" y1="36" x2="34" y2="36" stroke="url(#icE)" stroke-width="2"/>' .
            '<path d="M40 44 L52 32 L56 36 L44 48 Z" fill="none" stroke="url(#icE)" stroke-width="2"/>' .
            '</svg>',

        // Config editor — gears
        'config' => '<svg width="64" height="64" viewBox="0 0 64 64">' .
            $grad('icC', '#a78bfa', '#5b21b6') .
            '<circle cx="32" cy="32" r="10" fill="none" stroke="url(#icC)" stroke-width="2.4"/>' .
            '<circle cx="32" cy="32" r="4" fill="url(#icC)"/>' .
            '<g stroke="url(#icC)" stroke-width="2.4" stroke-linecap="round">' .
            '<line x1="32" y1="6" x2="32" y2="14"/><line x1="32" y1="50" x2="32" y2="58"/>' .
            '<line x1="6" y1="32" x2="14" y2="32"/><line x1="50" y1="32" x2="58" y2="32"/>' .
            '<line x1="14" y1="14" x2="20" y2="20"/><line x1="44" y1="44" x2="50" y2="50"/>' .
            '<line x1="14" y1="50" x2="20" y2="44"/><line x1="44" y1="20" x2="50" y2="14"/>' .
            '</g></svg>',

        // New zone — plus with sparkle
        'new' => '<svg width="64" height="64" viewBox="0 0 64 64">' .
            $grad('icN', '#fbbf24', '#b45309') .
            '<circle cx="32" cy="32" r="22" fill="none" stroke="url(#icN)" stroke-width="2.4"/>' .
            '<line x1="32" y1="20" x2="32" y2="44" stroke="url(#icN)" stroke-width="3"/>' .
            '<line x1="20" y1="32" x2="44" y2="32" stroke="url(#icN)" stroke-width="3"/>' .
            '</svg>',

        // TSIG keys — key
        'tsig' => '<svg width="64" height="64" viewBox="0 0 64 64">' .
            $grad('icT', '#f472b6', '#9d174d') .
            '<circle cx="20" cy="32" r="10" fill="none" stroke="url(#icT)" stroke-width="2.4"/>' .
            '<circle cx="20" cy="32" r="3" fill="url(#icT)"/>' .
            '<line x1="30" y1="32" x2="56" y2="32" stroke="url(#icT)" stroke-width="2.4"/>' .
            '<line x1="46" y1="32" x2="46" y2="40" stroke="url(#icT)" stroke-width="2.4"/>' .
            '<line x1="52" y1="32" x2="52" y2="42" stroke="url(#icT)" stroke-width="2.4"/>' .
            '</svg>',

        // DNSSEC — shield
        'dnssec' => '<svg width="64" height="64" viewBox="0 0 64 64">' .
            $grad('icD', '#22d3ee', '#0e7490') .
            '<path d="M32 6 L52 14 V32 C52 44 42 54 32 58 C22 54 12 44 12 32 V14 Z" fill="none" stroke="url(#icD)" stroke-width="2.4"/>' .
            '<path d="M22 32 L30 40 L44 24" fill="none" stroke="url(#icD)" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/>' .
            '</svg>',

        // Logging — terminal
        'logs' => '<svg width="64" height="64" viewBox="0 0 64 64">' .
            $grad('icL', '#94a3b8', '#1e293b') .
            '<rect x="6" y="12" width="52" height="40" rx="3" fill="none" stroke="url(#icL)" stroke-width="2.4"/>' .
            '<polyline points="14,24 22,32 14,40" fill="none" stroke="url(#icL)" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>' .
            '<line x1="28" y1="40" x2="48" y2="40" stroke="url(#icL)" stroke-width="2.4" stroke-linecap="round"/>' .
            '</svg>',

        // Stats — bar chart
        'stats' => '<svg width="64" height="64" viewBox="0 0 64 64">' .
            $grad('icS', '#f87171', '#b91c1c') .
            '<line x1="8" y1="56" x2="56" y2="56" stroke="url(#icS)" stroke-width="2.4"/>' .
            '<rect x="14" y="36" width="8" height="20" fill="url(#icS)"/>' .
            '<rect x="28" y="22" width="8" height="34" fill="url(#icS)"/>' .
            '<rect x="42" y="14" width="8" height="42" fill="url(#icS)"/>' .
            '</svg>',

        // Health — heartbeat
        'health' => '<svg width="64" height="64" viewBox="0 0 64 64">' .
            $grad('icH', '#4ade80', '#15803d') .
            '<circle cx="32" cy="32" r="24" fill="none" stroke="url(#icH)" stroke-width="2.4"/>' .
            '<polyline points="10,32 20,32 26,18 34,46 40,32 54,32" fill="none" stroke="url(#icH)" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/>' .
            '</svg>',

        // Secondary — link
        'secondary' => '<svg width="64" height="64" viewBox="0 0 64 64">' .
            $grad('icSec', '#c084fc', '#6d28d9') .
            '<rect x="6" y="20" width="22" height="24" rx="6" fill="none" stroke="url(#icSec)" stroke-width="2.4"/>' .
            '<rect x="36" y="20" width="22" height="24" rx="6" fill="none" stroke="url(#icSec)" stroke-width="2.4"/>' .
            '<line x1="22" y1="32" x2="42" y2="32" stroke="url(#icSec)" stroke-width="3" stroke-linecap="round"/>' .
            '</svg>',

        // Hub — cluster
        'hub' => '<svg width="64" height="64" viewBox="0 0 64 64">' .
            $grad('icHub', '#38bdf8', '#075985') .
            '<circle cx="32" cy="32" r="6" fill="url(#icHub)"/>' .
            '<circle cx="12" cy="14" r="5" fill="none" stroke="url(#icHub)" stroke-width="2"/>' .
            '<circle cx="52" cy="14" r="5" fill="none" stroke="url(#icHub)" stroke-width="2"/>' .
            '<circle cx="12" cy="50" r="5" fill="none" stroke="url(#icHub)" stroke-width="2"/>' .
            '<circle cx="52" cy="50" r="5" fill="none" stroke="url(#icHub)" stroke-width="2"/>' .
            '<line x1="16" y1="17" x2="28" y2="29" stroke="url(#icHub)" stroke-width="2"/>' .
            '<line x1="48" y1="17" x2="36" y2="29" stroke="url(#icHub)" stroke-width="2"/>' .
            '<line x1="16" y1="47" x2="28" y2="35" stroke="url(#icHub)" stroke-width="2"/>' .
            '<line x1="48" y1="47" x2="36" y2="35" stroke="url(#icHub)" stroke-width="2"/>' .
            '</svg>',
    ];
}

/**
 * Render the standard "phase scaffolding" status card so each scaffolded
 * page tells the user what's coming. Replaced as each page is wired up.
 */
function bind_phase_card(int $phase, string $purpose, array $endpoints = []): void {
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    echo '<div class="card" style="margin-bottom:1rem;border-left:4px solid var(--professional-blue, #2563eb)">';
    echo '<div class="card-header"><span>Phase ' . (int)$phase . ' — Scaffolding</span></div>';
    echo '<div style="padding:.85rem 1rem;font-size:.86rem;line-height:1.55">';
    echo '<p style="margin:0 0 .5rem"><strong>What this page will do:</strong> ' . $h($purpose) . '</p>';
    if (!empty($endpoints)) {
        echo '<p style="margin:0 0 .25rem"><strong>Backend endpoints (planned):</strong></p>';
        echo '<ul style="margin:.25rem 0 .25rem 1.25rem;padding:0;font-family:var(--mono, monospace);font-size:.78rem">';
        foreach ($endpoints as $ep) echo '<li>' . $h($ep) . '</li>';
        echo '</ul>';
    }
    echo '</div></div>';
}

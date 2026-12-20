<?php
$page_id = 'cloud-dns'; $page_title = 'Public DNS';

/* ================================================================
   AJAX API proxy — must run BEFORE header.php to prevent HTML output
   ================================================================ */
if (isset($_POST['ajax_action'])) {
    require_once __DIR__ . '/app/inc/config.php';
    require_once __DIR__ . '/app/inc/traits.db.class.php';
    require_once __DIR__ . '/app/inc/auth.php';
    $user = ss_current_user();
    if (!$user) { http_response_code(401); echo json_encode(['error' => 'unauthorized']); exit; }
    require_once __DIR__ . '/app/inc/cloud-agent.php';
    header('Content-Type: application/json');
    $action = $_POST['ajax_action'];

    switch ($action) {

        /* ── Overview / Status ── */
        case 'status':
            $ns0 = cloudAgent('us-west', '/services');
            $ns1 = cloudAgent('us-east', '/services');
            $health = cloudAgent('us-west', '/dns/health');
            echo json_encode(['ok' => true, 'ns0' => $ns0, 'ns1' => $ns1, 'health' => $health]);
            break;

        /* ── Zone list ── */
        case 'zones':
            $data = cloudAgent('us-west', '/dns/zones');
            echo json_encode(['ok' => true, 'data' => $data]);
            break;

        /* ── Add zone ── */
        case 'add_zone':
            $domain = trim($_POST['domain'] ?? '');
            if (!$domain || !preg_match('/^[a-z0-9][a-z0-9\.\-]+\.[a-z]{2,}$/i', $domain)) {
                echo json_encode(['ok' => false, 'error' => 'Invalid domain name']);
                break;
            }
            $result = cloudAgent('us-west', '/dns/zones', 'POST', ['domain' => $domain]);
            if ($result && !isset($result['error'])) {
                echo json_encode(['ok' => true, 'msg' => "Zone created: {$domain}"]);
            } else {
                echo json_encode(['ok' => false, 'error' => $result['error'] ?? 'Failed to create zone']);
            }
            break;

        /* ── Delete zone ── */
        case 'delete_zone':
            $domain = trim($_POST['domain'] ?? '');
            if (!$domain) { echo json_encode(['ok' => false, 'error' => 'Domain required']); break; }
            $result = cloudAgent('us-west', '/dns/zones', 'DELETE', ['domain' => $domain]);
            if ($result && !isset($result['error'])) {
                echo json_encode(['ok' => true, 'msg' => "Zone deleted: {$domain}"]);
            } else {
                echo json_encode(['ok' => false, 'error' => $result['error'] ?? 'Failed to delete zone']);
            }
            break;

        /* ── Check zone (named-checkzone) ── */
        case 'check_zone':
            $domain = trim($_POST['domain'] ?? '');
            if (!$domain) { echo json_encode(['ok' => false, 'error' => 'Domain required']); break; }
            $result = cloudAgent('us-west', '/exec', 'POST', [
                'command' => "named-checkzone " . escapeshellarg($domain) . " /etc/bind/zones/db." . escapeshellarg($domain) . " 2>&1"
            ]);
            $out = $result['output'] ?? $result['stdout'] ?? ($result['result'] ?? '');
            $valid = is_string($out) && strpos($out, 'OK') !== false;
            echo json_encode(['ok' => true, 'valid' => $valid, 'output' => $out]);
            break;

        /* ── Force transfer (rndc retransfer) ── */
        case 'retransfer':
            $domain = trim($_POST['domain'] ?? '');
            if (!$domain) { echo json_encode(['ok' => false, 'error' => 'Domain required']); break; }
            $result = cloudAgent('us-west', '/exec', 'POST', [
                'command' => "rndc retransfer " . escapeshellarg($domain) . " 2>&1"
            ]);
            $out = $result['output'] ?? $result['stdout'] ?? ($result['result'] ?? '');
            echo json_encode(['ok' => true, 'output' => $out]);
            break;

        /* ── Get zone records ── */
        case 'zone_records':
            $zone = trim($_POST['zone'] ?? '');
            if (!$zone) { echo json_encode(['ok' => false, 'error' => 'Zone required']); break; }
            $data = cloudAgent('us-west', '/dns/zone/' . urlencode($zone));
            echo json_encode(['ok' => true, 'data' => $data]);
            break;

        /* ── Add record ── */
        case 'add_record':
            $zone     = trim($_POST['zone'] ?? '');
            $name     = trim($_POST['name'] ?? '');
            $ttl      = (int)($_POST['ttl'] ?? 3600);
            $type     = strtoupper(trim($_POST['type'] ?? ''));
            $value    = trim($_POST['value'] ?? '');
            $priority = ($_POST['priority'] ?? '') !== '' ? (int)$_POST['priority'] : null;
            $weight   = ($_POST['weight'] ?? '') !== '' ? (int)$_POST['weight'] : null;
            $port     = ($_POST['port'] ?? '') !== '' ? (int)$_POST['port'] : null;

            if (!$zone || !$name || !$type || !$value) {
                echo json_encode(['ok' => false, 'error' => 'Zone, name, type, and value are required']);
                break;
            }

            $body = ['zone' => $zone, 'name' => $name, 'ttl' => $ttl, 'type' => $type, 'value' => $value];
            if ($priority !== null) $body['priority'] = $priority;
            if ($weight !== null)   $body['weight']   = $weight;
            if ($port !== null)     $body['port']     = $port;

            $result = cloudAgent('us-west', '/dns/zone/' . urlencode($zone) . '/records', 'POST', $body);
            if ($result && !isset($result['error'])) {
                echo json_encode(['ok' => true, 'msg' => "Record added to {$zone}"]);
            } else {
                echo json_encode(['ok' => false, 'error' => $result['error'] ?? 'Failed to add record']);
            }
            break;

        /* ── Update record ── */
        case 'update_record':
            $zone     = trim($_POST['zone'] ?? '');
            $record_id = trim($_POST['record_id'] ?? '');
            $name     = trim($_POST['name'] ?? '');
            $ttl      = (int)($_POST['ttl'] ?? 3600);
            $type     = strtoupper(trim($_POST['type'] ?? ''));
            $value    = trim($_POST['value'] ?? '');
            $priority = ($_POST['priority'] ?? '') !== '' ? (int)$_POST['priority'] : null;
            $weight   = ($_POST['weight'] ?? '') !== '' ? (int)$_POST['weight'] : null;
            $port     = ($_POST['port'] ?? '') !== '' ? (int)$_POST['port'] : null;
            $old_name  = trim($_POST['old_name'] ?? '');
            $old_type  = trim($_POST['old_type'] ?? '');
            $old_value = trim($_POST['old_value'] ?? '');

            if (!$zone || !$name || !$type || !$value) {
                echo json_encode(['ok' => false, 'error' => 'All fields required']);
                break;
            }

            $body = [
                'zone' => $zone, 'name' => $name, 'ttl' => $ttl, 'type' => $type, 'value' => $value,
                'old_name' => $old_name, 'old_type' => $old_type, 'old_value' => $old_value,
            ];
            if ($record_id) $body['record_id'] = $record_id;
            if ($priority !== null) $body['priority'] = $priority;
            if ($weight !== null)   $body['weight']   = $weight;
            if ($port !== null)     $body['port']     = $port;

            $result = cloudAgent('us-west', '/dns/zone/' . urlencode($zone) . '/records', 'POST', array_merge($body, ['action' => 'update']));
            if ($result && !isset($result['error'])) {
                echo json_encode(['ok' => true, 'msg' => 'Record updated']);
            } else {
                echo json_encode(['ok' => false, 'error' => $result['error'] ?? 'Failed to update record']);
            }
            break;

        /* ── Delete record ── */
        case 'delete_record':
            $zone  = trim($_POST['zone'] ?? '');
            $name  = trim($_POST['name'] ?? '');
            $type  = trim($_POST['type'] ?? '');
            $value = trim($_POST['value'] ?? '');
            $record_id = trim($_POST['record_id'] ?? '');

            if (!$zone || !$name || !$type) {
                echo json_encode(['ok' => false, 'error' => 'Zone, name, and type are required']);
                break;
            }

            $body = ['zone' => $zone, 'name' => $name, 'type' => $type, 'value' => $value];
            if ($record_id) $body['record_id'] = $record_id;

            $result = cloudAgent('us-west', '/dns/zone/' . urlencode($zone) . '/records', 'DELETE', $body);
            if ($result && !isset($result['error'])) {
                echo json_encode(['ok' => true, 'msg' => 'Record deleted']);
            } else {
                echo json_encode(['ok' => false, 'error' => $result['error'] ?? 'Failed to delete record']);
            }
            break;

        /* ── Query log ── */
        case 'querylog':
            $data = cloudAgent('us-west', '/dns/querylog');
            echo json_encode(['ok' => true, 'data' => $data]);
            break;

        /* ── Toggle query logging ── */
        case 'querylog_toggle':
            $result = cloudAgent('us-west', '/dns/querylog/toggle', 'POST', []);
            echo json_encode(['ok' => true, 'data' => $result]);
            break;

        /* ── Stats / Metrics ── */
        case 'stats':
            $data = cloudAgent('us-west', '/dns/stats');
            echo json_encode(['ok' => true, 'data' => $data]);
            break;

        /* ── Health ── */
        case 'health':
            $health = cloudAgent('us-west', '/dns/health');
            echo json_encode(['ok' => true, 'data' => $health]);
            break;

        /* ── Serial check (compare ns0 vs ns1) ── */
        case 'serial_check':
            $data = cloudAgent('us-west', '/dns/serial-check');
            echo json_encode(['ok' => true, 'data' => $data]);
            break;

        /* ── Config check ── */
        case 'config_check':
            $result = cloudAgent('us-west', '/exec', 'POST', [
                'command' => 'named-checkconf /etc/bind/named.conf 2>&1'
            ]);
            $out = $result['output'] ?? $result['stdout'] ?? ($result['result'] ?? '');
            $valid = is_string($out) && (trim($out) === '' || strpos($out, 'OK') !== false);
            echo json_encode(['ok' => true, 'valid' => $valid, 'output' => $out ?: 'Configuration OK']);
            break;

        /* ── Settings ── */
        case 'settings':
            $data = cloudAgent('us-west', '/dns/settings');
            echo json_encode(['ok' => true, 'data' => $data]);
            break;

        default:
            echo json_encode(['ok' => false, 'error' => 'Unknown action']);
    }
    exit;
}

/* ── Normal page render ── */
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/cloud-agent.php';
require_once __DIR__ . '/app/inc/bind-shared.php';
$bind_icons = bind_icon_set();
$bind_hub_cards = [
    ['bind-zones.php',          'Zones',           'List + filter every authoritative zone',                $bind_icons['zones']],
    ['bind-zone-editor.php',    'Zone Editor',     'Edit /etc/bind/zones/db.<zone> with validate + reload', $bind_icons['editor']],
    ['bind-config-editor.php',  'Config Editor',   'named.conf family editor (include traversal)',          $bind_icons['config']],
    ['bind-zone-new.php',       'New Zone Wizard', 'Template + DKIM + AXFR-to-ns1 verification',            $bind_icons['new']],
    ['bind-tsig-keys.php',      'TSIG Keys',       'Transfer-signature keys (mcaster1-xfr et al.)',         $bind_icons['tsig']],
    ['bind-dnssec.php',         'DNSSEC',          'Per-zone KSK + ZSK, inline-signing, DS export',         $bind_icons['dnssec']],
    ['bind-secondary.php',      'Secondary (ns1)', 'Slave zones + per-zone retransfer',                     $bind_icons['secondary']],
    ['bind-logging.php',        'Logs',            'Tail query / general / xfer channels',                  $bind_icons['logs']],
    ['bind-query-stats.php',    'Query Stats',     'rndc stats parsed into Chart.js graphs',                $bind_icons['stats']],
    ['bind-health.php',         'Health',          'Serial drift ns0 ↔ ns1, AXFR success, root hints',      $bind_icons['health']],
    ['dns-zones.php',           'Records (legacy)','Per-record CRUD over the existing /api/dns/v1 surface', $bind_icons['hub']],
    // ── Merged from cloud-dns-extra-cards.html (agent #38) ──
    ['bind-other-servers.php',  'Other DNS Servers', 'Trusted upstream forwarders and masters lists.',     $bind_icons['hub']],
    ['bind-acls.php',           'Access Control Lists', 'Named ACL groups for allow-query / allow-recursion / allow-transfer.', $bind_icons['dnssec']],
    ['bind-forwarding.php',     'HTTP Forwarding', 'GoDaddy-style 301 / 302 / masked redirects bound to a zone.', $bind_icons['secondary']],
    ['bind-addresses.php',      'Addresses & Topology', 'listen-on / listen-on-v6 / query-source / notify-source.', $bind_icons['hub']],
    ['bind-misc-options.php',   'Miscellaneous Options', 'Recursion, DNSSEC validation, version hiding, cache size.', $bind_icons['config']],
    ['bind-control-interface.php', 'Control Interface (rndc)', 'controls{} stanza + Setup RNDC wizard. Key bytes never displayed.', $bind_icons['config']],
    ['bind-zone-defaults.php',  'Zone Defaults',   'Wizard defaults: SOA timing, NS / MX, SPF / DMARC templates.', $bind_icons['new']],
    ['bind-tls.php',            'BIND TLS — DoT & DoH', 'DNS-over-TLS (853) and DNS-over-HTTPS (443) listeners + LE cert.', $bind_icons['dnssec']],
];
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<!-- Page header -->
<div class="page-header">
    <h1>Public DNS</h1>
    <p>BIND9 authoritative DNS management across OVH infrastructure</p>
</div>

<!-- ================================================================
     BIND9 Hub — card grid linking to every BIND page
     ================================================================ -->
<div class="card" style="margin-bottom:1.25rem">
    <div class="card-header"><span>BIND9 Management</span><span style="font-size:.78rem;color:var(--text-light);font-weight:400">ns0.mcaster1.net + ns1.mcaster1.net · TSIG-gated AXFR</span></div>
    <div style="padding:1rem;display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:.85rem">
        <?php foreach ($bind_hub_cards as $card): list($url, $title, $desc, $icon) = $card; ?>
        <a href="/<?= $h($url) ?>" style="display:flex;flex-direction:column;gap:.5rem;padding:.85rem;border:1px solid var(--border-light, #e5e7eb);border-radius:10px;background:var(--bg-card, #fff);text-decoration:none;color:inherit;transition:transform .12s ease,box-shadow .12s ease"
           onmouseover="this.style.transform='translateY(-2px)';this.style.boxShadow='0 6px 18px rgba(0,0,0,.08)'"
           onmouseout="this.style.transform='';this.style.boxShadow=''">
            <div style="display:flex;align-items:center;gap:.6rem">
                <div style="flex:0 0 48px"><?= preg_replace('/width="64"/','width="48"', preg_replace('/height="64"/','height="48"',$icon)) ?></div>
                <div style="font-weight:700;font-size:.95rem"><?= $h($title) ?></div>
            </div>
            <div style="font-size:.78rem;color:var(--text-secondary);line-height:1.4"><?= $h($desc) ?></div>
            <div style="font-size:.74rem;color:var(--mcaster-blue, #2563eb);font-weight:600;margin-top:auto">Open →</div>
        </a>
        <?php endforeach; ?>
    </div>
</div>

<!-- Chart.js for metrics visualization -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>

<!-- Tab navigation -->
<div class="tabs" id="dns-tabs">
    <button class="tab active" data-t="overview">Dashboard</button>
    <button class="tab" data-t="zones">Zones</button>
    <button class="tab" data-t="editor">Zone Editor</button>
    <button class="tab" data-t="settings">Settings</button>
</div>

<!-- ================================================================
     TAB 1 — OVERVIEW
     ================================================================ -->
<div class="tab-content active" id="t-overview">

    <!-- Status cards -->
    <div class="grid-4" style="margin-bottom:1.25rem">
        <div class="stat-card">
            <div class="stat-value" id="ov-zone-count">--</div>
            <div class="stat-label">Domains</div>
        </div>
        <div class="stat-card">
            <div class="stat-value" style="font-size:1.2rem" id="ov-ns0-badge">
                <span class="badge badge-gray">Checking...</span>
            </div>
            <div class="stat-label">ns0 (US-West)</div>
        </div>
        <div class="stat-card">
            <div class="stat-value" style="font-size:1.2rem" id="ov-ns1-badge">
                <span class="badge badge-gray">Checking...</span>
            </div>
            <div class="stat-label">ns1 (US-East)</div>
        </div>
        <div class="stat-card">
            <div class="stat-value" style="font-size:1.2rem">
                <span class="badge badge-blue">TSIG</span>
            </div>
            <div class="stat-label">Zone Transfer Security</div>
        </div>
    </div>

    <!-- Architecture diagram -->
    <div class="card" style="margin-bottom:1.25rem">
        <div class="card-header">DNS Architecture</div>
        <div style="display:flex;align-items:center;justify-content:center;gap:2rem;padding:.75rem 0;flex-wrap:wrap">
            <div style="text-align:center;padding:1rem 1.5rem;background:var(--bg-accent);border-radius:var(--radius-lg);border:2px solid var(--professional-blue)">
                <div style="font-weight:800;font-size:.9rem;color:var(--professional-blue)">ns0.mcaster1.net</div>
                <div style="font-size:.75rem;color:var(--text-secondary)">15.204.91.208</div>
                <div style="font-size:.72rem;color:var(--text-light)">Primary (Master)</div>
                <span class="badge badge-gray" id="arch-ns0" style="margin-top:.3rem">Checking</span>
            </div>
            <div style="display:flex;flex-direction:column;align-items:center;gap:.15rem">
                <svg width="60" height="20" viewBox="0 0 60 20"><defs><marker id="ah" markerWidth="8" markerHeight="6" refX="8" refY="3" orient="auto"><polygon points="0 0, 8 3, 0 6" fill="var(--mcaster-blue)"/></marker></defs><line x1="0" y1="10" x2="52" y2="10" stroke="var(--mcaster-blue)" stroke-width="2" marker-end="url(#ah)"/></svg>
                <div style="font-size:.65rem;font-weight:700;color:var(--mcaster-blue);letter-spacing:.04em">TSIG AXFR</div>
            </div>
            <div style="text-align:center;padding:1rem 1.5rem;background:var(--bg-accent);border-radius:var(--radius-lg);border:2px solid var(--purple)">
                <div style="font-weight:800;font-size:.9rem;color:var(--purple)">ns1.mcaster1.net</div>
                <div style="font-size:.75rem;color:var(--text-secondary)">135.148.27.174</div>
                <div style="font-size:.72rem;color:var(--text-light)">Secondary (Slave)</div>
                <span class="badge badge-gray" id="arch-ns1" style="margin-top:.3rem">Checking</span>
            </div>
        </div>
    </div>

    <!-- Metrics — front and center -->
    <div class="grid-4" style="margin-bottom:1rem">
        <div class="stat-card"><div class="stat-value" id="met-queries">--</div><div class="stat-label">Total Queries</div></div>
        <div class="stat-card"><div class="stat-value" id="met-responses">--</div><div class="stat-label">Responses Sent</div></div>
        <div class="stat-card"><div class="stat-value" id="met-auth">--</div><div class="stat-label">Authoritative</div></div>
        <div class="stat-card"><div class="stat-value" id="met-transfers">--</div><div class="stat-label">Zone Transfers</div></div>
    </div>

    <!-- Charts -->
    <div class="grid-2" style="margin-bottom:1rem">
        <div class="card">
            <div class="card-header">Query Types</div>
            <div style="padding:.8rem;height:280px"><canvas id="chart-query-types"></canvas></div>
        </div>
        <div class="card">
            <div class="card-header">Response Codes</div>
            <div style="padding:.8rem;height:280px"><canvas id="chart-rcodes"></canvas></div>
        </div>
    </div>

    <!-- Health + Cache side by side -->
    <div class="grid-2" style="margin-bottom:1rem">
        <div class="card">
            <div class="card-header">Health Check</div>
            <table>
                <tr><td style="font-weight:600;color:var(--text-secondary)">Config</td><td id="health-config"><span class="badge badge-gray">Checking</span></td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">BIND Version</td><td id="health-version">--</td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">Uptime</td><td id="health-uptime">--</td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">Workers</td><td id="health-workers">--</td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">Memory</td><td id="health-memory">--</td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">Zones Loaded</td><td id="health-zones-loaded">--</td></tr>
            </table>
        </div>
        <div class="card">
            <div class="card-header">Cache &amp; Server Stats</div>
            <div style="padding:.4rem .8rem;height:260px"><canvas id="chart-cache"></canvas></div>
            <table id="met-server-table" style="margin-top:.3rem">
                <tr><td colspan="2" class="ec2-loading">Loading...</td></tr>
            </table>
        </div>
    </div>

    <!-- Serial sync check -->
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">
            <span>Zone Serial Sync (ns0 ↔ ns1)</span>
            <button class="ec2-btn ec2-btn-sm" onclick="loadSerialCheck()">Check</button>
        </div>
        <table id="serial-check-table">
            <thead><tr><th>Domain</th><th>ns0 Serial</th><th>ns1 Serial</th><th>Sync</th></tr></thead>
            <tbody id="serial-check-tbody"><tr><td colspan="4" style="text-align:center;color:var(--text-light)">Click Check to compare serials</td></tr></tbody>
        </table>
    </div>

    <!-- Collapsible raw stats -->
    <div class="card">
        <div class="card-header" style="cursor:pointer" onclick="var el=document.getElementById('met-raw');el.style.display=el.style.display==='none'?'block':'none'">
            Raw Statistics <span style="font-size:.72rem;color:var(--text-light)">(click to expand)</span>
        </div>
        <pre id="met-raw" style="max-height:300px;overflow:auto;padding:.8rem;font-size:.72rem;background:var(--bg-accent);display:none">Loading...</pre>
    </div>
</div>

<!-- ================================================================
     TAB 2 — ZONES
     ================================================================ -->
<div class="tab-content" id="t-zones">

    <div class="card" style="margin-bottom:1.25rem">
        <div class="card-header">
            <span>Zone Files <span style="font-weight:400;color:var(--text-light);font-size:.8rem" id="zone-count-label"></span></span>
            <div style="display:flex;gap:.4rem">
                <button class="ec2-btn ec2-btn-sm" onclick="loadZones()">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6"/><path d="M1 20v-6h6"/><path d="M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/></svg>
                    Refresh
                </button>
                <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="toggleEl('add-zone-form')">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Add Zone
                </button>
            </div>
        </div>

        <!-- Add Zone form (hidden) -->
        <div id="add-zone-form" style="display:none;margin-bottom:1rem;padding:.75rem;background:var(--bg-accent);border-radius:var(--radius);border:1px solid var(--border-light)">
            <div style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                <div style="flex:1;min-width:200px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Domain Name</label>
                    <input type="text" id="new-zone-domain" class="ec2-input" placeholder="example.com">
                </div>
                <button class="ec2-btn ec2-btn-primary" onclick="addZone()">Create Zone</button>
                <button class="ec2-btn" onclick="toggleEl('add-zone-form')">Cancel</button>
            </div>
        </div>

        <div class="ec2-grid-container">
            <table class="ec2-grid" id="zones-grid">
                <thead>
                    <tr>
                        <th>Domain</th>
                        <th>Serial</th>
                        <th>Records</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody id="zones-tbody">
                    <tr><td colspan="6" class="ec2-loading">Loading zones...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ================================================================
     TAB 3 — ZONE EDITOR (star feature)
     ================================================================ -->
<div class="tab-content" id="t-editor">

    <!-- Zone selector bar -->
    <div style="display:flex;gap:.5rem;align-items:center;margin-bottom:1rem;flex-wrap:wrap">
        <label style="font-size:.85rem;font-weight:600">Zone:</label>
        <select id="editor-zone-select" class="ec2-input" style="width:auto;min-width:220px" onchange="loadZoneRecords()">
            <option value="">-- Select a zone --</option>
        </select>
        <button class="ec2-btn ec2-btn-sm" onclick="loadZoneRecords()">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6"/><path d="M1 20v-6h6"/><path d="M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/></svg>
            Reload
        </button>
        <span id="editor-zone-serial" style="font-size:.78rem;color:var(--text-light);margin-left:auto"></span>
    </div>

    <!-- Add record form -->
    <div class="card" style="margin-bottom:1rem" id="add-record-card">
        <div class="card-header">
            <span>Add Record</span>
            <button class="ec2-btn ec2-btn-sm" onclick="toggleEl('add-record-body')">Toggle</button>
        </div>
        <div id="add-record-body" style="padding:.75rem">
            <div style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                <div style="min-width:140px;flex:1">
                    <label style="display:block;font-size:.76rem;font-weight:600;margin-bottom:.2rem">Name</label>
                    <input type="text" id="rec-name" class="ec2-input" placeholder="@ or subdomain">
                </div>
                <div style="width:80px">
                    <label style="display:block;font-size:.76rem;font-weight:600;margin-bottom:.2rem">TTL</label>
                    <input type="number" id="rec-ttl" class="ec2-input" value="3600" min="60">
                </div>
                <div style="width:120px">
                    <label style="display:block;font-size:.76rem;font-weight:600;margin-bottom:.2rem">Type</label>
                    <select id="rec-type" class="ec2-input" onchange="onRecordTypeChange()">
                        <option value="A">A</option>
                        <option value="AAAA">AAAA</option>
                        <option value="CNAME">CNAME</option>
                        <option value="MX">MX</option>
                        <option value="TXT">TXT</option>
                        <option value="SRV">SRV</option>
                        <option value="NS">NS</option>
                        <option value="PTR">PTR</option>
                        <option value="CAA">CAA</option>
                    </select>
                </div>
                <div style="min-width:160px;flex:2">
                    <label style="display:block;font-size:.76rem;font-weight:600;margin-bottom:.2rem">Value</label>
                    <input type="text" id="rec-value" class="ec2-input" placeholder="IP address or target">
                </div>
                <div style="width:70px" id="rec-priority-wrap">
                    <label style="display:block;font-size:.76rem;font-weight:600;margin-bottom:.2rem">Priority</label>
                    <input type="number" id="rec-priority" class="ec2-input" placeholder="10" min="0">
                </div>
                <div style="width:70px;display:none" id="rec-weight-wrap">
                    <label style="display:block;font-size:.76rem;font-weight:600;margin-bottom:.2rem">Weight</label>
                    <input type="number" id="rec-weight" class="ec2-input" placeholder="0" min="0">
                </div>
                <div style="width:70px;display:none" id="rec-port-wrap">
                    <label style="display:block;font-size:.76rem;font-weight:600;margin-bottom:.2rem">Port</label>
                    <input type="number" id="rec-port" class="ec2-input" placeholder="443" min="0">
                </div>
                <button class="ec2-btn ec2-btn-primary" onclick="addRecord()">Add</button>
            </div>
        </div>
    </div>

    <!-- Records table -->
    <div class="card">
        <div class="card-header">
            <span>Records <span id="records-count" style="font-weight:400;color:var(--text-light);font-size:.8rem"></span></span>
        </div>
        <div class="ec2-grid-container" id="records-container">
            <table class="ec2-grid" id="records-grid">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>TTL</th>
                        <th>Type</th>
                        <th>Value</th>
                        <th>Priority</th>
                        <th style="width:140px">Actions</th>
                    </tr>
                </thead>
                <tbody id="records-tbody">
                    <tr><td colspan="6" class="ec2-empty"><p>Select a zone to view records</p></td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ================================================================
     TAB 4 — SETTINGS
     ================================================================ -->
<div class="tab-content" id="t-settings">
    <div class="grid-2" style="margin-bottom:1rem">
        <div class="card">
            <div class="card-header">BIND9 Configuration</div>
            <table>
                <tr><td style="width:140px;font-weight:600;color:var(--text-secondary)">Config File</td><td><code>/etc/bind/named.conf</code></td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">Zone Directory</td><td><code>/etc/bind/zones/</code></td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">ns0 (Primary)</td><td><code>15.204.91.208</code> — US-West</td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">ns1 (Secondary)</td><td><code>135.148.27.174</code> — US-East</td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">Transfer Auth</td><td><span class="badge badge-blue">TSIG (hmac-sha256)</span></td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">Agent Port</td><td><code>9590</code></td></tr>
            </table>
        </div>
        <div class="card">
            <div class="card-header">Zone Transfer Settings</div>
            <table>
                <tr><td style="width:140px;font-weight:600;color:var(--text-secondary)">TSIG Key</td><td><code>mcaster1-xfr</code></td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">Algorithm</td><td>hmac-sha256</td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">ns0 Role</td><td>Primary (Master) — all zones</td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">ns1 Role</td><td>Secondary (Slave) — AXFR from ns0</td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">Serial Format</td><td>YYYYMMDDNN</td></tr>
                <tr><td style="font-weight:600;color:var(--text-secondary)">Auto-increment</td><td><span class="badge badge-green">Enabled</span> on record changes</td></tr>
            </table>
        </div>
    </div>
    <div class="card">
        <div class="card-header">named.conf.options</div>
        <div id="settings-named-conf" style="padding:.5rem">
            <button class="ec2-btn ec2-btn-sm" onclick="loadNamedConf()">Load Config</button>
        </div>
    </div>
</div>

<!-- ================================================================
     EDIT RECORD MODAL
     ================================================================ -->
<div id="edit-modal" class="ss-modal" style="display:none">
    <div class="ss-modal-content" style="max-width:650px">
        <div class="ss-modal-header">
            <h2>Edit DNS Record</h2>
            <button class="ss-modal-close" onclick="closeEditModal()">&times;</button>
        </div>
        <div id="edit-modal-body">
            <input type="hidden" id="edit-zone">
            <input type="hidden" id="edit-record-id">
            <input type="hidden" id="edit-old-name">
            <input type="hidden" id="edit-old-type">
            <input type="hidden" id="edit-old-value">
            <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:.75rem">
                <div style="min-width:140px;flex:1">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Name</label>
                    <input type="text" id="edit-name" class="ec2-input">
                </div>
                <div style="width:80px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">TTL</label>
                    <input type="number" id="edit-ttl" class="ec2-input" min="60">
                </div>
                <div style="width:120px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Type</label>
                    <select id="edit-type" class="ec2-input" onchange="onEditTypeChange()">
                        <option value="A">A</option>
                        <option value="AAAA">AAAA</option>
                        <option value="CNAME">CNAME</option>
                        <option value="MX">MX</option>
                        <option value="TXT">TXT</option>
                        <option value="SRV">SRV</option>
                        <option value="NS">NS</option>
                        <option value="PTR">PTR</option>
                        <option value="CAA">CAA</option>
                    </select>
                </div>
            </div>
            <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:.75rem">
                <div style="min-width:200px;flex:2">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Value</label>
                    <input type="text" id="edit-value" class="ec2-input">
                </div>
                <div style="width:80px" id="edit-priority-wrap">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Priority</label>
                    <input type="number" id="edit-priority" class="ec2-input" min="0">
                </div>
                <div style="width:80px;display:none" id="edit-weight-wrap">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Weight</label>
                    <input type="number" id="edit-weight" class="ec2-input" min="0">
                </div>
                <div style="width:80px;display:none" id="edit-port-wrap">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Port</label>
                    <input type="number" id="edit-port" class="ec2-input" min="0">
                </div>
            </div>
            <div style="display:flex;gap:.5rem;justify-content:flex-end">
                <button class="ec2-btn" onclick="closeEditModal()">Cancel</button>
                <button class="ec2-btn ec2-btn-primary" onclick="saveEditRecord()">Save Changes</button>
            </div>
        </div>
    </div>
</div>

</main>

<script>
/* ================================================================
   Tab system
   ================================================================ */
const tabs = document.querySelectorAll('#dns-tabs .tab');
const panes = document.querySelectorAll('.tab-content');
let currentTab = 'overview';
let qlTimer = null;
let allQueryLogs = [];
let allZonesCache = [];

tabs.forEach(t => t.addEventListener('click', () => {
    tabs.forEach(x => x.classList.remove('active'));
    panes.forEach(x => x.classList.remove('active'));
    t.classList.add('active');
    currentTab = t.dataset.t;
    document.getElementById('t-' + currentTab).classList.add('active');
    onTabActivated(currentTab);
}));

function onTabActivated(tab) {
    switch (tab) {
        case 'overview':  loadOverview();     break;
        case 'zones':     loadZones();        break;
        case 'editor':    populateZoneSelector(); break;
        // querylog tab removed
        // metrics + health are on the dashboard tab now
        case 'settings':  break; // static content, no load needed
    }
}

/* ================================================================
   Helpers
   ================================================================ */
function toggleEl(id) {
    const el = document.getElementById(id);
    el.style.display = el.style.display === 'none' ? 'block' : 'none';
}

function closeEditModal() {
    document.getElementById('edit-modal').style.display = 'none';
}

function esc(s) {
    if (!s && s !== 0) return '';
    const d = document.createElement('div');
    d.textContent = String(s);
    return d.innerHTML;
}

async function dnsPost(action, extra) {
    const fd = new FormData();
    fd.append('ajax_action', action);
    if (extra) {
        for (const [k, v] of Object.entries(extra)) {
            if (v !== null && v !== undefined) fd.append(k, v);
        }
    }
    try {
        const r = await fetch(window.location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' });
        return await r.json();
    } catch (e) {
        return { ok: false, error: e.message };
    }
}

function svcBadge(status) {
    if (status === 'active') return '<span class="badge badge-green">Online</span>';
    if (status === 'inactive' || status === 'dead') return '<span class="badge badge-red">Offline</span>';
    return '<span class="badge badge-yellow">' + esc(status) + '</span>';
}

function extractNamedStatus(svcData) {
    if (!svcData) return 'unreachable';
    if (svcData.services) {
        for (const svc of svcData.services) {
            if ((svc.name || svc.unit || '') === 'named') return svc.status || svc.active || 'unknown';
        }
    }
    if (svcData.named) return svcData.named;
    return 'unknown';
}

/* ================================================================
   TAB 1 — OVERVIEW
   ================================================================ */
async function loadOverview() {
    const [statusRes, zonesRes, healthRes] = await Promise.all([
        dnsPost('status'),
        dnsPost('zones'),
        dnsPost('health')
    ]);

    // NS status
    const ns0 = statusRes.ok ? extractNamedStatus(statusRes.ns0) : 'unreachable';
    const ns1 = statusRes.ok ? extractNamedStatus(statusRes.ns1) : 'unreachable';
    document.getElementById('ov-ns0-badge').innerHTML = svcBadge(ns0);
    document.getElementById('ov-ns1-badge').innerHTML = svcBadge(ns1);
    document.getElementById('arch-ns0').outerHTML = (ns0 === 'active')
        ? '<span class="badge badge-green" id="arch-ns0">Active</span>'
        : '<span class="badge badge-red" id="arch-ns0">Down</span>';
    document.getElementById('arch-ns1').outerHTML = (ns1 === 'active')
        ? '<span class="badge badge-green" id="arch-ns1">Active</span>'
        : '<span class="badge badge-red" id="arch-ns1">Down</span>';

    // Zone count
    let zoneCount = 0;
    if (zonesRes.ok && zonesRes.data) {
        const zd = zonesRes.data.zones || zonesRes.data;
        if (Array.isArray(zd)) zoneCount = zd.length;
    }
    document.getElementById('ov-zone-count').textContent = zoneCount;

    // Populate health check table on dashboard
    if (healthRes.ok && healthRes.data) {
        const hd = healthRes.data;
        document.getElementById('health-config').innerHTML = hd.config_ok || hd.config_valid
            ? '<span class="badge badge-green">OK</span>'
            : '<span class="badge badge-red">Error</span>';
        document.getElementById('health-version').textContent = hd.version || '--';
        document.getElementById('health-uptime').textContent = hd.uptime || '--';
        document.getElementById('health-workers').textContent = hd.workers || hd.worker_threads || '--';
        document.getElementById('health-memory').textContent = hd.memory || hd.memory_usage || '--';
        document.getElementById('health-zones-loaded').textContent = hd.zones_loaded || '--';
    }

    // Load metrics charts
    loadMetrics();
}

/* ================================================================
   TAB 2 — ZONES
   ================================================================ */
async function loadZones() {
    document.getElementById('zones-tbody').innerHTML = '<tr><td colspan="6" class="ec2-loading">Loading zones...</td></tr>';
    const res = await dnsPost('zones');

    if (!res.ok || !res.data) {
        document.getElementById('zones-tbody').innerHTML = '<tr><td colspan="6" class="ec2-empty"><p>Could not load zones. Agent may be unreachable.</p></td></tr>';
        document.getElementById('zone-count-label').textContent = '';
        return;
    }

    const zones = res.data.zones || res.data;
    if (!Array.isArray(zones) || zones.length === 0) {
        document.getElementById('zones-tbody').innerHTML = '<tr><td colspan="6" class="ec2-empty"><p>No zones found.</p></td></tr>';
        document.getElementById('zone-count-label').textContent = '(0)';
        return;
    }

    allZonesCache = zones;
    document.getElementById('zone-count-label').textContent = '(' + zones.length + ')';

    let html = '';
    zones.forEach(z => {
        const domain = z.domain || z.name || '';
        const serial = z.serial || '---';
        const records = z.record_count || z.records || '---';
        const ztype = z.type || 'master';
        const status = z.status || (z.valid === false ? 'error' : 'valid');
        const statusBadge = status === 'valid' || status === 'ok'
            ? '<span class="badge badge-green">Valid</span>'
            : '<span class="badge badge-red">Error</span>';
        const typeBadge = ztype === 'master' || ztype === 'primary'
            ? '<span class="badge badge-blue">Primary</span>'
            : '<span class="badge badge-purple">Secondary</span>';

        html += '<tr>'
            + '<td style="font-weight:600">' + esc(domain) + '</td>'
            + '<td><code style="font-size:.75rem">' + esc(serial) + '</code></td>'
            + '<td>' + esc(records) + '</td>'
            + '<td>' + typeBadge + '</td>'
            + '<td>' + statusBadge + '</td>'
            + '<td style="white-space:nowrap">'
            +   '<button class="ec2-btn ec2-btn-sm" style="font-size:.72rem" onclick="editZone(\'' + esc(domain) + '\')">Edit</button> '
            +   '<button class="ec2-btn ec2-btn-sm" style="font-size:.72rem" onclick="checkZone(\'' + esc(domain) + '\')">Check</button> '
            +   '<button class="ec2-btn ec2-btn-sm" style="font-size:.72rem" onclick="retransferZone(\'' + esc(domain) + '\')">Transfer</button> '
            +   '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" style="font-size:.72rem" onclick="deleteZone(\'' + esc(domain) + '\')">Delete</button>'
            + '</td>'
            + '</tr>';
    });
    document.getElementById('zones-tbody').innerHTML = html;
}

async function addZone() {
    const domain = document.getElementById('new-zone-domain').value.trim();
    if (!domain) { ssToast('Enter a domain name', 'error'); return; }
    const res = await dnsPost('add_zone', { domain });
    if (res.ok) {
        ssToast(res.msg || 'Zone created', '');
        document.getElementById('new-zone-domain').value = '';
        document.getElementById('add-zone-form').style.display = 'none';
        loadZones();
    } else {
        ssToast(res.error || 'Failed to create zone', 'error');
    }
}

async function deleteZone(domain) {
    if (!confirm('Delete zone "' + domain + '"? This will remove all records and cannot be undone.')) return;
    const res = await dnsPost('delete_zone', { domain });
    if (res.ok) {
        ssToast(res.msg || 'Zone deleted', '');
        loadZones();
    } else {
        ssToast(res.error || 'Failed to delete zone', 'error');
    }
}

async function checkZone(domain) {
    ssToast('Checking zone ' + domain + '...', 'warn');
    const res = await dnsPost('check_zone', { domain });
    if (res.ok) {
        if (res.valid) {
            ssToast(domain + ': Zone check OK', '');
        } else {
            ssToast(domain + ': Zone check FAILED - ' + (res.output || ''), 'error');
        }
    } else {
        ssToast(res.error || 'Check failed', 'error');
    }
}

async function retransferZone(domain) {
    if (!confirm('Force AXFR retransfer for "' + domain + '" to ns1?')) return;
    const res = await dnsPost('retransfer', { domain });
    if (res.ok) {
        ssToast('Retransfer initiated for ' + domain, '');
    } else {
        ssToast(res.error || 'Retransfer failed', 'error');
    }
}

function editZone(domain) {
    // Switch to Zone Editor tab and select this zone
    tabs.forEach(x => x.classList.remove('active'));
    panes.forEach(x => x.classList.remove('active'));
    document.querySelector('[data-t="editor"]').classList.add('active');
    document.getElementById('t-editor').classList.add('active');
    currentTab = 'editor';
    populateZoneSelector().then(() => {
        document.getElementById('editor-zone-select').value = domain;
        loadZoneRecords();
    });
}

/* ================================================================
   TAB 3 — ZONE EDITOR
   ================================================================ */
async function populateZoneSelector() {
    const sel = document.getElementById('editor-zone-select');
    const currentVal = sel.value;

    if (allZonesCache.length === 0) {
        const res = await dnsPost('zones');
        if (res.ok && res.data) {
            allZonesCache = res.data.zones || res.data;
            if (!Array.isArray(allZonesCache)) allZonesCache = [];
        }
    }

    sel.innerHTML = '<option value="">-- Select a zone --</option>';
    allZonesCache.forEach(z => {
        const d = z.domain || z.name || '';
        const opt = document.createElement('option');
        opt.value = d;
        opt.textContent = d;
        sel.appendChild(opt);
    });

    if (currentVal) sel.value = currentVal;
}

async function loadZoneRecords() {
    const zone = document.getElementById('editor-zone-select').value;
    if (!zone) {
        document.getElementById('records-tbody').innerHTML = '<tr><td colspan="6" class="ec2-empty"><p>Select a zone to view records</p></td></tr>';
        document.getElementById('records-count').textContent = '';
        document.getElementById('editor-zone-serial').textContent = '';
        return;
    }

    document.getElementById('records-tbody').innerHTML = '<tr><td colspan="6" class="ec2-loading">Loading records for ' + esc(zone) + '...</td></tr>';

    const res = await dnsPost('zone_records', { zone });

    if (!res.ok || !res.data) {
        document.getElementById('records-tbody').innerHTML = '<tr><td colspan="6" class="ec2-empty"><p>Could not load records.</p></td></tr>';
        return;
    }

    const records = res.data.records || res.data;
    const serial = res.data.serial || '';
    document.getElementById('editor-zone-serial').textContent = serial ? 'Serial: ' + serial : '';

    if (!Array.isArray(records) || records.length === 0) {
        document.getElementById('records-tbody').innerHTML = '<tr><td colspan="6" class="ec2-empty"><p>No records found for this zone.</p></td></tr>';
        document.getElementById('records-count').textContent = '(0)';
        return;
    }

    document.getElementById('records-count').textContent = '(' + records.length + ')';

    let html = '';
    records.forEach((r, idx) => {
        const name = r.name || r.host || '';
        const ttl  = r.ttl || '';
        const type = r.type || '';
        const value = r.value || r.data || r.rdata || '';
        const priority = r.priority !== undefined && r.priority !== null ? r.priority : '';
        const rid = r.id || r.record_id || idx;

        // Type badge colors
        let typeBadge = '<span class="badge badge-blue">' + esc(type) + '</span>';
        if (type === 'MX') typeBadge = '<span class="badge badge-purple">' + esc(type) + '</span>';
        if (type === 'TXT') typeBadge = '<span class="badge badge-yellow">' + esc(type) + '</span>';
        if (type === 'CNAME') typeBadge = '<span class="badge badge-green">' + esc(type) + '</span>';
        if (type === 'NS') typeBadge = '<span class="badge" style="background:#64748b;color:#fff">' + esc(type) + '</span>';
        if (type === 'SOA') typeBadge = '<span class="badge" style="background:#6366f1;color:#fff">' + esc(type) + '</span>';
        if (type === 'SRV') typeBadge = '<span class="badge" style="background:#0891b2;color:#fff">' + esc(type) + '</span>';
        if (type === 'CAA') typeBadge = '<span class="badge" style="background:#b45309;color:#fff">' + esc(type) + '</span>';

        const recJson = JSON.stringify(r).replace(/'/g, "\\'").replace(/"/g, '&quot;');

        html += '<tr>'
            + '<td style="font-weight:600;font-size:.82rem"><code>' + esc(name) + '</code></td>'
            + '<td style="font-size:.8rem">' + esc(ttl) + '</td>'
            + '<td>' + typeBadge + '</td>'
            + '<td style="font-size:.8rem;max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="' + esc(value) + '"><code>' + esc(value) + '</code></td>'
            + '<td style="font-size:.8rem">' + esc(priority) + '</td>'
            + '<td style="white-space:nowrap">'
            +   '<button class="ec2-btn ec2-btn-sm" style="font-size:.72rem" onclick=\'openEditModal(' + recJson + ')\'>'
            +     '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>'
            +     ' Edit</button> '
            +   '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" style="font-size:.72rem" onclick="deleteRecord(\'' + esc(name) + '\',\'' + esc(type) + '\',\'' + esc(value).replace(/'/g, "\\'") + '\',\'' + esc(rid) + '\')">'
            +     '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/></svg>'
            +     ' Delete</button>'
            + '</td>'
            + '</tr>';
    });
    document.getElementById('records-tbody').innerHTML = html;
}

/* Record type field visibility */
function onRecordTypeChange() {
    const type = document.getElementById('rec-type').value;
    const needsPriority = ['MX', 'SRV'].includes(type);
    const needsSrv = type === 'SRV';
    document.getElementById('rec-priority-wrap').style.display = needsPriority ? 'block' : 'none';
    document.getElementById('rec-weight-wrap').style.display = needsSrv ? 'block' : 'none';
    document.getElementById('rec-port-wrap').style.display = needsSrv ? 'block' : 'none';

    // Update placeholder hints
    const valInput = document.getElementById('rec-value');
    switch (type) {
        case 'A':     valInput.placeholder = 'IPv4 address (e.g. 192.168.1.1)'; break;
        case 'AAAA':  valInput.placeholder = 'IPv6 address'; break;
        case 'CNAME': valInput.placeholder = 'Target hostname (e.g. www.example.com.)'; break;
        case 'MX':    valInput.placeholder = 'Mail server (e.g. mail.example.com.)'; break;
        case 'TXT':   valInput.placeholder = 'Text value (e.g. v=spf1 ...)'; break;
        case 'SRV':   valInput.placeholder = 'Target host (e.g. sip.example.com.)'; break;
        case 'NS':    valInput.placeholder = 'Nameserver (e.g. ns0.example.com.)'; break;
        case 'PTR':   valInput.placeholder = 'Target hostname'; break;
        case 'CAA':   valInput.placeholder = '0 issue "letsencrypt.org"'; break;
        default:      valInput.placeholder = 'Value'; break;
    }
}
// Initialize on load
onRecordTypeChange();

function onEditTypeChange() {
    const type = document.getElementById('edit-type').value;
    const needsPriority = ['MX', 'SRV'].includes(type);
    const needsSrv = type === 'SRV';
    document.getElementById('edit-priority-wrap').style.display = needsPriority ? 'block' : 'none';
    document.getElementById('edit-weight-wrap').style.display = needsSrv ? 'block' : 'none';
    document.getElementById('edit-port-wrap').style.display = needsSrv ? 'block' : 'none';
}

async function addRecord() {
    const zone = document.getElementById('editor-zone-select').value;
    if (!zone) { ssToast('Select a zone first', 'error'); return; }

    const name  = document.getElementById('rec-name').value.trim();
    const ttl   = document.getElementById('rec-ttl').value;
    const type  = document.getElementById('rec-type').value;
    const value = document.getElementById('rec-value').value.trim();

    if (!name || !value) { ssToast('Name and value are required', 'error'); return; }

    const extra = { zone, name, ttl, type, value };
    if (['MX', 'SRV'].includes(type)) extra.priority = document.getElementById('rec-priority').value;
    if (type === 'SRV') {
        extra.weight = document.getElementById('rec-weight').value;
        extra.port   = document.getElementById('rec-port').value;
    }

    const res = await dnsPost('add_record', extra);
    if (res.ok) {
        ssToast(res.msg || 'Record added', '');
        document.getElementById('rec-name').value = '';
        document.getElementById('rec-value').value = '';
        document.getElementById('rec-priority').value = '';
        document.getElementById('rec-weight').value = '';
        document.getElementById('rec-port').value = '';
        loadZoneRecords();
    } else {
        ssToast(res.error || 'Failed to add record', 'error');
    }
}

function openEditModal(record) {
    document.getElementById('edit-modal').style.display = 'flex';
    document.getElementById('edit-zone').value      = document.getElementById('editor-zone-select').value;
    document.getElementById('edit-record-id').value = record.id || record.record_id || '';
    document.getElementById('edit-old-name').value  = record.name || record.host || '';
    document.getElementById('edit-old-type').value  = record.type || '';
    document.getElementById('edit-old-value').value = record.value || record.data || record.rdata || '';
    document.getElementById('edit-name').value      = record.name || record.host || '';
    document.getElementById('edit-ttl').value       = record.ttl || 3600;
    document.getElementById('edit-type').value      = record.type || 'A';
    document.getElementById('edit-value').value     = record.value || record.data || record.rdata || '';
    document.getElementById('edit-priority').value  = record.priority !== undefined && record.priority !== null ? record.priority : '';
    document.getElementById('edit-weight').value    = record.weight || '';
    document.getElementById('edit-port').value      = record.port || '';
    onEditTypeChange();
}

async function saveEditRecord() {
    const zone      = document.getElementById('edit-zone').value;
    const record_id = document.getElementById('edit-record-id').value;
    const name      = document.getElementById('edit-name').value.trim();
    const ttl       = document.getElementById('edit-ttl').value;
    const type      = document.getElementById('edit-type').value;
    const value     = document.getElementById('edit-value').value.trim();
    const old_name  = document.getElementById('edit-old-name').value;
    const old_type  = document.getElementById('edit-old-type').value;
    const old_value = document.getElementById('edit-old-value').value;

    if (!name || !value) { ssToast('Name and value are required', 'error'); return; }

    const extra = { zone, record_id, name, ttl, type, value, old_name, old_type, old_value };
    if (['MX', 'SRV'].includes(type)) extra.priority = document.getElementById('edit-priority').value;
    if (type === 'SRV') {
        extra.weight = document.getElementById('edit-weight').value;
        extra.port   = document.getElementById('edit-port').value;
    }

    const res = await dnsPost('update_record', extra);
    if (res.ok) {
        ssToast(res.msg || 'Record updated', '');
        closeEditModal();
        loadZoneRecords();
    } else {
        ssToast(res.error || 'Failed to update record', 'error');
    }
}

async function deleteRecord(name, type, value, rid) {
    const zone = document.getElementById('editor-zone-select').value;
    if (!confirm('Delete ' + type + ' record "' + name + '" (' + value + ')?')) return;
    const res = await dnsPost('delete_record', { zone, name, type, value, record_id: rid });
    if (res.ok) {
        ssToast(res.msg || 'Record deleted', '');
        loadZoneRecords();
    } else {
        ssToast(res.error || 'Failed to delete record', 'error');
    }
}

/* ================================================================
   TAB 4 — QUERY LOG
   ================================================================ */
async function loadQueryLog() {
    document.getElementById('ql-tbody').innerHTML = '<tr><td colspan="5" class="ec2-loading">Loading query log...</td></tr>';
    const res = await dnsPost('querylog');

    if (!res.ok || !res.data) {
        document.getElementById('ql-tbody').innerHTML = '<tr><td colspan="5" class="ec2-empty"><p>No query log data available. Query logging may be disabled.</p></td></tr>';
        document.getElementById('ql-count').textContent = '';
        document.getElementById('ql-status').textContent = 'Query logging may be disabled';
        return;
    }

    const entries = res.data.entries || res.data.queries || res.data;
    allQueryLogs = Array.isArray(entries) ? entries : [];
    const enabled = res.data.enabled !== undefined ? res.data.enabled : null;

    if (enabled !== null) {
        const btn = document.getElementById('ql-toggle-btn');
        btn.textContent = enabled ? 'Disable Query Logging' : 'Enable Query Logging';
        btn.className = enabled ? 'ec2-btn ec2-btn-sm ec2-btn-danger' : 'ec2-btn ec2-btn-sm ec2-btn-primary';
    }

    document.getElementById('ql-status').textContent = 'Last updated: ' + new Date().toLocaleTimeString();
    filterQueryLog();
}

function filterQueryLog() {
    const domainFilter = document.getElementById('ql-filter-domain').value.toLowerCase();
    const clientFilter = document.getElementById('ql-filter-client').value.toLowerCase();
    const typeFilter   = document.getElementById('ql-filter-type').value;

    let filtered = allQueryLogs.filter(e => {
        const query  = (e.query || e.domain || e.name || '').toLowerCase();
        const client = (e.client || e.source || e.client_ip || '').toLowerCase();
        const qtype  = (e.type || e.qtype || '').toUpperCase();
        if (domainFilter && !query.includes(domainFilter)) return false;
        if (clientFilter && !client.includes(clientFilter)) return false;
        if (typeFilter && qtype !== typeFilter) return false;
        return true;
    });

    // Limit display to last 200
    filtered = filtered.slice(-200);
    document.getElementById('ql-count').textContent = '(' + filtered.length + ')';

    if (filtered.length === 0) {
        document.getElementById('ql-tbody').innerHTML = '<tr><td colspan="5" class="ec2-empty"><p>No matching queries found.</p></td></tr>';
        return;
    }

    let html = '';
    filtered.forEach(e => {
        const ts     = e.timestamp || e.time || '';
        const client = e.client || e.source || e.client_ip || '';
        const query  = e.query || e.domain || e.name || '';
        const qtype  = e.type || e.qtype || '';
        const resp   = e.response || e.rcode || e.status || '';
        const respBadge = (resp === 'NOERROR' || resp === 'ok')
            ? '<span class="badge badge-green">' + esc(resp) + '</span>'
            : (resp === 'NXDOMAIN' ? '<span class="badge badge-yellow">' + esc(resp) + '</span>'
            : '<span class="badge badge-gray">' + esc(resp) + '</span>');

        html += '<tr>'
            + '<td style="font-size:.78rem;white-space:nowrap"><code>' + esc(ts) + '</code></td>'
            + '<td style="font-size:.78rem"><code>' + esc(client) + '</code></td>'
            + '<td style="font-weight:600;font-size:.82rem">' + esc(query) + '</td>'
            + '<td><span class="badge badge-blue">' + esc(qtype) + '</span></td>'
            + '<td>' + respBadge + '</td>'
            + '</tr>';
    });
    document.getElementById('ql-tbody').innerHTML = html;
}

async function toggleQueryLogging() {
    const res = await dnsPost('querylog_toggle');
    if (res.ok) {
        const enabled = res.data && res.data.enabled;
        ssToast('Query logging ' + (enabled ? 'enabled' : 'disabled'), '');
        loadQueryLog();
    } else {
        ssToast('Failed to toggle query logging', 'error');
    }
}

function toggleAutoRefresh() {
    if (qlTimer) { clearInterval(qlTimer); qlTimer = null; }
    if (document.getElementById('ql-autorefresh').checked) {
        qlTimer = setInterval(() => { if (currentTab === 'querylog') loadQueryLog(); }, 10000);
    }
}

/* ================================================================
   TAB 5 — METRICS
   ================================================================ */
async function loadMetrics() {
    const res = await dnsPost('stats');

    if (!res.ok || !res.data) {
        document.getElementById('met-queries').textContent = '--';
        document.getElementById('met-responses').textContent = '--';
        document.getElementById('met-cache-hits').textContent = '--';
        document.getElementById('met-cache-misses').textContent = '--';
        document.getElementById('met-raw').textContent = 'Could not retrieve statistics from agent.';
        return;
    }

    const d = res.data;
    const raw = d.raw || '';

    // Parse stats from raw rndc output — get the LAST dump only
    const dumps = raw.split('+++ Statistics Dump +++');
    const lastDump = dumps.length > 1 ? dumps[dumps.length - 1] : raw;

    function xStat(label) {
        const re = new RegExp('(\\d+)\\s+' + label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'i');
        const m = lastDump.match(re);
        return m ? parseInt(m[1]) : 0;
    }

    // Stat cards
    document.getElementById('met-queries').textContent = xStat('QUERY').toLocaleString();
    document.getElementById('met-responses').textContent = xStat('responses sent').toLocaleString();
    document.getElementById('met-auth').textContent = xStat('queries resulted in authoritative answer').toLocaleString();
    document.getElementById('met-transfers').textContent = xStat('requested transfers completed').toLocaleString();

    // Query Types chart (doughnut)
    const queryTypes = {A: xStat('^A$') || xStat('\\bA\\b'), AAAA: xStat('AAAA'), MX: xStat('MX'), TXT: xStat('\\bTXT\\b'), NS: xStat('\\bNS\\b'), CNAME: xStat('CNAME'), SOA: xStat('SOA'), SRV: xStat('SRV'), DNSKEY: xStat('DNSKEY'), HTTPS: xStat('HTTPS'), Other: xStat('Others')};
    // Better parsing: extract from Incoming Queries section
    const iqSection = lastDump.split('++ Incoming Queries ++')[1]?.split('++')[0] || '';
    const qtData = {};
    iqSection.split('\n').forEach(line => {
        const m = line.trim().match(/^(\d+)\s+(.+)$/);
        if (m) qtData[m[2].trim()] = parseInt(m[1]);
    });

    if (window._chartQT) window._chartQT.destroy();
    const qtLabels = Object.keys(qtData).filter(k => qtData[k] > 50);
    const qtValues = qtLabels.map(k => qtData[k]);
    const qtColors = ['#3b82f6','#22c55e','#f59e0b','#ef4444','#8b5cf6','#ec4899','#06b6d4','#f97316','#6366f1','#14b8a6','#64748b'];
    window._chartQT = new Chart(document.getElementById('chart-query-types'), {
        type: 'doughnut',
        data: { labels: qtLabels, datasets: [{ data: qtValues, backgroundColor: qtColors.slice(0, qtLabels.length), borderWidth: 0 }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'right', labels: { font: { size: 11 }, padding: 8 } } } }
    });

    // Response Codes chart (bar)
    const rcodes = {NOERROR: xStat('NOERROR'), NXDOMAIN: xStat('NXDOMAIN'), REFUSED: xStat('REFUSED'), FORMERR: xStat('FORMERR')};
    if (window._chartRC) window._chartRC.destroy();
    window._chartRC = new Chart(document.getElementById('chart-rcodes'), {
        type: 'bar',
        data: { labels: Object.keys(rcodes), datasets: [{ label: 'Count', data: Object.values(rcodes), backgroundColor: ['#22c55e','#ef4444','#f59e0b','#8b5cf6'], borderRadius: 4 }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { font: { size: 10 } } }, x: { ticks: { font: { size: 11 } } } } }
    });

    // Cache chart (pie)
    const cacheHits = xStat('cache hits');
    const cacheMisses = xStat('cache misses');
    if (window._chartCache) window._chartCache.destroy();
    window._chartCache = new Chart(document.getElementById('chart-cache'), {
        type: 'pie',
        data: { labels: ['Cache Hits', 'Cache Misses'], datasets: [{ data: [cacheHits, cacheMisses], backgroundColor: ['#22c55e','#ef4444'], borderWidth: 0 }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom', labels: { font: { size: 11 } } } } }
    });

    // Server stats table
    const serverStats = [
        ['IPv4 Requests', xStat('IPv4 requests received').toLocaleString()],
        ['TCP Requests', xStat('TCP requests received').toLocaleString()],
        ['EDNS Requests', xStat('requests with EDNS.0. received').toLocaleString()],
        ['TSIG Requests', xStat('requests with TSIG received').toLocaleString()],
        ['Auth Rejected', xStat('auth queries rejected').toLocaleString()],
        ['Successful Answers', xStat('queries resulted in successful answer').toLocaleString()],
        ['NXDOMAIN', xStat('queries resulted in NXDOMAIN').toLocaleString()],
        ['Zone Transfers', xStat('requested transfers completed').toLocaleString()],
        ['Notifies Sent', (xStat('IPv4 notifies sent') + xStat('IPv6 notifies sent')).toLocaleString()],
    ];
    document.getElementById('met-server-table').innerHTML = serverStats.map(([k,v]) =>
        '<tr><td style="font-weight:600;color:var(--text-secondary);font-size:.82rem">' + k + '</td><td style="font-variant-numeric:tabular-nums">' + v + '</td></tr>'
    ).join('');

    // Raw output
    document.getElementById('met-raw').textContent = raw;
}

/* ================================================================
   TAB 6 — HEALTH
   ================================================================ */
async function loadHealth() {
    const res = await dnsPost('health');

    if (res.ok && res.data) {
        const d = res.data;
        document.getElementById('health-memory').textContent = d.memory || d.memory_usage || '--';
        document.getElementById('health-workers').textContent = d.workers || d.worker_threads || '--';
        document.getElementById('health-uptime').textContent = d.uptime || '--';
        document.getElementById('health-version').textContent = d.version || '--';
    } else {
        document.getElementById('health-memory').textContent = '--';
        document.getElementById('health-workers').textContent = '--';
        document.getElementById('health-uptime').textContent = '--';
        document.getElementById('health-version').textContent = '--';
    }
}

async function runConfigCheck() {
    document.getElementById('config-check-body').innerHTML = '<div class="ec2-loading">Running named-checkconf...</div>';
    const res = await dnsPost('config_check');
    if (res.ok) {
        const icon = res.valid
            ? '<span class="badge badge-green" style="margin-right:.5rem">PASS</span>'
            : '<span class="badge badge-red" style="margin-right:.5rem">FAIL</span>';
        document.getElementById('config-check-body').innerHTML = '<div style="padding:.5rem">' + icon
            + '<pre class="ec2-pre" style="display:inline-block;margin-top:.5rem;width:100%">' + esc(res.output) + '</pre></div>';
    } else {
        document.getElementById('config-check-body').innerHTML = '<div style="padding:.5rem"><span class="badge badge-red">Error</span> '
            + esc(res.error || 'Config check failed') + '</div>';
    }
}

async function loadSerialCheck() {
    document.getElementById('serial-tbody').innerHTML = '<tr><td colspan="4" class="ec2-loading">Comparing serials across ns0 and ns1...</td></tr>';
    const res = await dnsPost('serial_check');

    if (!res.ok || !res.data) {
        document.getElementById('serial-tbody').innerHTML = '<tr><td colspan="4" class="ec2-empty"><p>Could not retrieve serial data.</p></td></tr>';
        return;
    }

    const zones = res.data.zones || res.data;
    if (!Array.isArray(zones) || zones.length === 0) {
        document.getElementById('serial-tbody').innerHTML = '<tr><td colspan="4" class="ec2-empty"><p>No zone serial data returned.</p></td></tr>';
        return;
    }

    let html = '';
    zones.forEach(z => {
        const domain = z.zone || z.domain || z.name || '';
        const ns0Serial = z.ns0_serial || z.primary_serial || z.master_serial || '---';
        const ns1Serial = z.ns1_serial || z.secondary_serial || z.slave_serial || '---';
        const synced = (String(ns0Serial) === String(ns1Serial));
        const syncBadge = synced
            ? '<span style="color:#16a34a;font-weight:700">&#10003; In Sync</span>'
            : '<span style="color:#ef4444;font-weight:700">&#10007; Out of Sync</span>';

        html += '<tr>'
            + '<td style="font-weight:600">' + esc(domain) + '</td>'
            + '<td><code style="font-size:.78rem">' + esc(ns0Serial) + '</code></td>'
            + '<td><code style="font-size:.78rem">' + esc(ns1Serial) + '</code></td>'
            + '<td>' + syncBadge + '</td>'
            + '</tr>';
    });
    document.getElementById('serial-tbody').innerHTML = html;
}

/* ================================================================
   TAB 7 — SETTINGS
   ================================================================ */
async function loadSettings() {
    const [settingsRes, healthRes] = await Promise.all([
        dnsPost('settings'),
        dnsPost('health')
    ]);

    // Version from health
    if (healthRes.ok && healthRes.data) {
        document.getElementById('set-version').textContent = healthRes.data.version || '--';
    }

    if (!settingsRes.ok || !settingsRes.data) {
        document.getElementById('set-forwarders').innerHTML = '<div class="ec2-empty"><p>Could not load settings.</p></div>';
        document.getElementById('set-acls').innerHTML = '<div class="ec2-empty"><p>Could not load settings.</p></div>';
        return;
    }

    const d = settingsRes.data;

    // Config values
    document.getElementById('set-listen').textContent = d.listen_on || d.listen || 'any';
    document.getElementById('set-recursion').textContent = d.recursion || 'no';
    document.getElementById('set-dnssec').textContent = d.dnssec || d.dnssec_validation || '--';

    // Forwarders
    const fwd = d.forwarders || [];
    if (Array.isArray(fwd) && fwd.length > 0) {
        let fHtml = '<table class="data-table">';
        fwd.forEach((f, i) => {
            const addr = typeof f === 'string' ? f : (f.address || f.ip || '');
            fHtml += '<tr><td style="width:40px;font-weight:600;color:var(--text-secondary)">#' + (i+1) + '</td><td><code>' + esc(addr) + '</code></td></tr>';
        });
        fHtml += '</table>';
        document.getElementById('set-forwarders').innerHTML = fHtml;
    } else {
        document.getElementById('set-forwarders').innerHTML = '<div style="font-size:.82rem;color:var(--text-light);padding:.5rem">No forwarders configured (authoritative-only)</div>';
    }

    // ACLs
    const acls = d.acls || d.access_lists || [];
    if (Array.isArray(acls) && acls.length > 0) {
        let aHtml = '<table class="data-table"><thead><tr><th>Name</th><th>Networks</th></tr></thead><tbody>';
        acls.forEach(a => {
            const name = typeof a === 'string' ? a : (a.name || '');
            const nets = Array.isArray(a.networks) ? a.networks.join(', ') : (a.networks || a.value || '');
            aHtml += '<tr><td style="font-weight:600">' + esc(name) + '</td><td><code style="font-size:.78rem">' + esc(nets) + '</code></td></tr>';
        });
        aHtml += '</tbody></table>';
        document.getElementById('set-acls').innerHTML = aHtml;
    } else {
        document.getElementById('set-acls').innerHTML = '<div style="font-size:.82rem;color:var(--text-light);padding:.5rem">No custom ACLs configured</div>';
    }

    // TSIG
    document.getElementById('set-tsig-name').textContent = d.tsig_key || d.tsig_name || '--';
    document.getElementById('set-tsig-algo').textContent = d.tsig_algorithm || 'hmac-sha256';
    document.getElementById('set-tsig-policy').textContent = d.transfer_policy || d.allow_transfer || 'key-based';
}

/* ================================================================
   Initial load
   ================================================================ */
loadOverview();

// Load named.conf for settings tab
async function loadNamedConf() {
    const el = document.getElementById('settings-named-conf');
    el.innerHTML = '<div class="ec2-loading">Loading config...</div>';
    const res = await dnsPost('exec_cmd', {command: 'cat /etc/bind/named.conf.options 2>/dev/null || cat /etc/bind/named.conf 2>/dev/null | head -100'});
    if (res.ok && res.data) {
        const output = res.data.stdout || res.data.output || res.data.raw || JSON.stringify(res.data);
        el.innerHTML = '<pre style="padding:.8rem;font-size:.78rem;background:var(--bg-accent);border-radius:8px;max-height:400px;overflow:auto">' + esc(output) + '</pre>';
    } else {
        el.innerHTML = '<pre style="padding:.8rem;color:var(--red)">Could not load config</pre>';
    }
}

// Cleanup auto-refresh on page unload
window.addEventListener('beforeunload', () => { if (qlTimer) clearInterval(qlTimer); });
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

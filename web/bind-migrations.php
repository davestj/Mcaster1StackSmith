<?php
/**
 * BIND Domain Migrations — track domains migrating from GoDaddy (or another
 * registrar) onto our authoritative NS cluster (ns0+ns1.mcaster1.net).
 *
 * Status detection per domain:
 *   - "managed"   — zone present on ns0 AND public NS records point at us
 *   - "ready"     — zone present on ns0 but registrar NS still elsewhere
 *                   (next action: flip NS at the registrar)
 *   - "missing"   — domain claimed by us but no zone on ns0 yet
 *                   (next action: run bind-zone-new wizard)
 *   - "external"  — domain not in our scope (info-only)
 *
 * Inputs:
 *   - Local catalog (`web/app/inc/bind-domain-catalog.php`) — the canonical
 *     list of every domain we own / are migrating, plus which registrar.
 *   - Agent /dns/serial-check — live "is this zone on ns0+ns1?" answer.
 *   - dig NS @8.8.8.8 against the public Internet — checks what
 *     nameservers the domain currently advertises.
 */

$page_id    = 'cloud-dns';
$page_title = 'BIND Domain Migrations';

require_once __DIR__ . '/app/inc/bind-shared.php';

// ────────────────────────────────────────────────────────────────────
// Domain catalog — easy to extend; this lives in PHP for now (could
// move to a `dns_domain_catalog` table later if Dave wants per-row UI).
// ────────────────────────────────────────────────────────────────────
function migrations_catalog(): array {
    return [
        // Already on our NS (17 zones)
        ['domain' => 'mcaster1.net',             'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'audiorealm.net',           'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'spacialalumni.com',        'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'stjohnguitars.com',        'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'thepriestgame.com',        'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'shoutcast.one',            'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'casterclub.ai',            'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'mediacast1.cloud',         'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'beyondthehorizonlabs.com', 'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'constantfarmer.com',       'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'constantgrower.com',       'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'mcaster1.pro',             'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'mcaster1.live',            'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'webcasteru.com',           'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'lyndenradio.com',          'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'brokenwell.net',           'registrar' => 'godaddy',  'status_hint' => 'managed'],
        ['domain' => 'casterclub.org',           'registrar' => 'godaddy',  'status_hint' => 'managed'],

        // Migrated batch — zones live on ns0/ns1 — registrar NS flip pending
        ['domain' => 'audiorealm.live',          'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'bthlcorp.org',             'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'bthlradio.com',            'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'casterclub.com',           'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'casterclub.net',           'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'castit.cloud',             'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'dnknet.com',               'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'dnknet.net',               'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'bthlcorp.com',             'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'bthlcorp.net',             'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'davestj.com',              'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'davidstj.com',             'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'stargate-framework.com',   'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'stargate-framework.space', 'registrar' => 'godaddy',  'status_hint' => 'ready'],
        ['domain' => 'stargateframework.space',  'registrar' => 'godaddy',  'status_hint' => 'ready',
         'note'    => '301-forwards to stargate-framework.space (no-dash variant).'],

        // External / kept at registrar (info-only)
        ['domain' => 'mcaster1.com',             'registrar' => 'godaddy',  'status_hint' => 'external',
         'note'    => 'Stays at GoDaddy — Zoho mail + Sectigo wildcard.'],
        ['domain' => 'spacialnet.live',          'registrar' => 'godaddy',  'status_hint' => 'external',
         'note'    => 'Auto-renew Off — expires 2026-04-18. Decision pending.'],
        ['domain' => 'stlorenzophotography.com', 'registrar' => 'godaddy',  'status_hint' => 'external',
         'note'    => 'In GoDaddy redemption (expired 2026-03-04, auto-renew Off). Recover or drop.'],
        ['domain' => 'stlorenzostudio.com',      'registrar' => 'godaddy',  'status_hint' => 'external',
         'note'    => 'In GoDaddy redemption (expired 2026-03-04, auto-renew Off). Recover or drop.'],
    ];
}

// ────────────────────────────────────────────────────────────────────
// Live status check — combines agent serial data with public NS dig.
// ────────────────────────────────────────────────────────────────────
function migrations_check_public_ns(string $domain): array {
    $out = [];
    $code = 0;
    // dig over the public 8.8.8.8 resolver — bypasses our own caches.
    @exec('dig +short +time=3 +tries=1 NS ' . escapeshellarg($domain) . ' @8.8.8.8 2>/dev/null',
          $out, $code);
    $ns = [];
    foreach ($out as $line) {
        $line = trim(rtrim($line, '.'));
        if ($line !== '') $ns[] = strtolower($line);
    }
    sort($ns);
    return $ns;
}

function migrations_classify(array $row, array $serial_zones, array $public_ns): string {
    $domain = $row['domain'];

    // Find this domain's serial-check entry, if any.
    $on_cluster = false;
    foreach ($serial_zones as $z) {
        if (strtolower($z['domain'] ?? '') === strtolower($domain)) {
            $on_cluster = !empty($z['ns0_serial']);
            break;
        }
    }

    $public = $public_ns[$domain] ?? [];
    $on_our_ns = false;
    foreach ($public as $n) {
        if ($n === 'ns0.mcaster1.net' || $n === 'ns1.mcaster1.net') {
            $on_our_ns = true;
            break;
        }
    }

    if (($row['status_hint'] ?? '') === 'external') return 'external';
    if ($on_cluster && $on_our_ns)  return 'managed';
    if ($on_cluster && !$on_our_ns) return 'ready';
    if (!$on_cluster)                return 'missing';
    return 'unknown';
}

bind_handle_ajax([
    'list' => function (array $p, array $u): array {
        $catalog = migrations_catalog();
        $serials = bind_agent('/dns/serial-check');
        $zones   = ($serials && is_array($serials['zones'] ?? null)) ? $serials['zones'] : [];

        $public_ns = [];
        foreach ($catalog as $row) {
            $public_ns[$row['domain']] = migrations_check_public_ns($row['domain']);
        }

        $entries = [];
        foreach ($catalog as $row) {
            $status = migrations_classify($row, $zones, $public_ns);
            $entries[] = [
                'domain'     => $row['domain'],
                'registrar'  => $row['registrar'] ?? 'unknown',
                'status'     => $status,
                'public_ns'  => $public_ns[$row['domain']],
                'note'       => $row['note'] ?? '',
            ];
        }

        $counts = [
            'managed'  => 0, 'ready' => 0, 'missing' => 0,
            'external' => 0, 'unknown' => 0,
        ];
        foreach ($entries as $e) $counts[$e['status']] = ($counts[$e['status']] ?? 0) + 1;

        return ['ok' => true, 'entries' => $entries, 'counts' => $counts];
    },
]);

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<style>
.mig-tiles { display:grid; grid-template-columns:repeat(5,1fr); gap:.85rem; margin-bottom:1rem; }
.mig-tile { background:var(--surface,#fff); border:1px solid var(--border-light,#e2e8f0); border-radius:10px; padding:.85rem 1rem; }
.mig-tile .label { font-size:.72rem; text-transform:uppercase; letter-spacing:.05em; color:var(--text-secondary,#6b7280); margin-bottom:.3rem; }
.mig-tile .num { font-family:var(--mono,monospace); font-weight:700; font-size:1.7rem; line-height:1; }
.mig-tile.managed  .num { color:#16a34a; }
.mig-tile.ready    .num { color:#d97706; }
.mig-tile.missing  .num { color:#dc2626; }
.mig-tile.external .num { color:#6b7280; }
.mig-tile.unknown  .num { color:#a16207; }

.mig-table { width:100%; border-collapse:collapse; font-size:.86rem; }
.mig-table th, .mig-table td { padding:.5rem .65rem; border-bottom:1px solid var(--border-light,#e2e8f0); }
.mig-table thead th { background:var(--surface-2,#f8fafc); text-align:left; font-weight:600; font-size:.78rem; text-transform:uppercase; letter-spacing:.05em; color:var(--text-secondary,#6b7280); }
.mig-table tr:hover td { background:#f8fafc; }
.mig-table .ns-list { font-family:var(--mono,monospace); font-size:.75rem; color:var(--text-secondary,#6b7280); }

.badge-managed  { background:#dcfce7; color:#166534; border:1px solid #bbf7d0; }
.badge-ready    { background:#fef3c7; color:#92400e; border:1px solid #fde68a; }
.badge-missing  { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }
.badge-external { background:#f1f5f9; color:#475569; border:1px solid #cbd5e1; }
.badge-unknown  { background:#fef9c3; color:#713f12; border:1px solid #fde047; }

.mig-instructions { background:#eff6ff; border:1px solid #bfdbfe; color:#1e3a8a; border-radius:10px; padding:.85rem 1rem; margin-bottom:1rem; font-size:.88rem; }
.mig-instructions code { background:#dbeafe; padding:.1rem .35rem; border-radius:4px; }
</style>

<main style="padding:1rem;max-width:1400px;margin:0 auto">

<?php bind_page_header(
    'Domain Migrations',
    'Track which domains have moved onto ns0/ns1.mcaster1.net and which still need a registrar NS flip.',
    $icons['secondary']
); ?>

<div class="mig-instructions">
    <strong>How to flip a domain from a registrar to us:</strong>
    1) Confirm the zone shows <code>ready</code> below. 2) Log into the registrar (e.g. GoDaddy) and change the nameservers to <code>ns0.mcaster1.net</code> and <code>ns1.mcaster1.net</code>. 3) Wait for global propagation (1–48h depending on TTL). 4) Refresh this page — status flips to <span class="badge badge-managed">managed</span>.
</div>

<div class="mig-tiles">
    <div class="mig-tile managed"><div class="label">Managed</div><div class="num" id="c-managed">—</div></div>
    <div class="mig-tile ready"><div class="label">Ready (NS flip pending)</div><div class="num" id="c-ready">—</div></div>
    <div class="mig-tile missing"><div class="label">Zone missing</div><div class="num" id="c-missing">—</div></div>
    <div class="mig-tile external"><div class="label">External (info)</div><div class="num" id="c-external">—</div></div>
    <div class="mig-tile unknown"><div class="label">Unknown</div><div class="num" id="c-unknown">—</div></div>
</div>

<div class="card">
    <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.65rem">
        <span>Domain Catalog</span>
        <div style="display:flex;gap:.65rem;align-items:center">
            <input id="domain-search" type="search" class="bh-search" placeholder="Filter…" style="padding:.45rem .7rem;border:1px solid var(--border-light,#e2e8f0);border-radius:8px;font-size:.86rem;min-width:220px">
            <select id="status-filter" style="padding:.45rem .7rem;border:1px solid var(--border-light,#e2e8f0);border-radius:8px;font-size:.86rem">
                <option value="">All statuses</option>
                <option value="managed">Managed</option>
                <option value="ready">Ready (NS flip pending)</option>
                <option value="missing">Zone missing</option>
                <option value="external">External</option>
                <option value="unknown">Unknown</option>
            </select>
            <button class="ec2-btn ec2-btn-sm" onclick="loadMigrations()">Refresh</button>
        </div>
    </div>
    <table class="mig-table">
        <thead><tr>
            <th>Domain</th>
            <th>Registrar</th>
            <th>Status</th>
            <th>Public NS</th>
            <th></th>
        </tr></thead>
        <tbody id="rows"><tr><td colspan="5" style="text-align:center;padding:1.5rem">Loading…</td></tr></tbody>
    </table>
</div>

</main>

<script>
let lastEntries = [];

async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false,error:e.message}; }
}
function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

function statusBadge(s){
    return '<span class="badge badge-' + esc(s) + '">' + esc(s) + '</span>';
}

function actionFor(e){
    if (e.status === 'missing') {
        return '<a href="/bind-zone-new.php?domain=' + encodeURIComponent(e.domain) + '" class="ec2-btn ec2-btn-sm">Create zone</a>';
    }
    if (e.status === 'managed' || e.status === 'ready') {
        return '<a href="/bind-zone-editor.php?zone=' + encodeURIComponent(e.domain) + '" class="ec2-btn ec2-btn-sm">Edit zone</a>';
    }
    return '';
}

function applyFilter(){
    const q = (document.getElementById('domain-search').value || '').toLowerCase().trim();
    const st = document.getElementById('status-filter').value;
    const tbody = document.getElementById('rows');
    if (!Array.isArray(lastEntries) || lastEntries.length === 0){
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:1.5rem"><em>No domains</em></td></tr>';
        return;
    }
    const rows = lastEntries.filter(e => {
        if (q && !e.domain.toLowerCase().includes(q)) return false;
        if (st && e.status !== st) return false;
        return true;
    });
    if (rows.length === 0){
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:1.5rem"><em>No domains match</em></td></tr>';
        return;
    }
    let html = '';
    rows.forEach(e => {
        const ns = Array.isArray(e.public_ns) && e.public_ns.length
            ? e.public_ns.join(', ')
            : '<em>(no NS resolved)</em>';
        html += '<tr>'
              + '<td><strong>' + esc(e.domain) + '</strong>'
              + (e.note ? '<div style="font-size:.78rem;color:var(--text-secondary,#6b7280)">' + esc(e.note) + '</div>' : '')
              + '</td>'
              + '<td>' + esc(e.registrar) + '</td>'
              + '<td>' + statusBadge(e.status) + '</td>'
              + '<td class="ns-list">' + ns + '</td>'
              + '<td>' + actionFor(e) + '</td>'
              + '</tr>';
    });
    tbody.innerHTML = html;
}

async function loadMigrations(){
    const r = await dnsPost('list');
    if (!r.ok) {
        document.getElementById('rows').innerHTML = '<tr><td colspan="5" style="text-align:center;padding:1.5rem;color:#dc2626">' + esc(r.error || 'load failed') + '</td></tr>';
        return;
    }
    lastEntries = r.entries || [];
    const c = r.counts || {};
    document.getElementById('c-managed').textContent  = c.managed  || 0;
    document.getElementById('c-ready').textContent    = c.ready    || 0;
    document.getElementById('c-missing').textContent  = c.missing  || 0;
    document.getElementById('c-external').textContent = c.external || 0;
    document.getElementById('c-unknown').textContent  = c.unknown  || 0;
    applyFilter();
}

document.getElementById('domain-search').addEventListener('input', applyFilter);
document.getElementById('status-filter').addEventListener('change', applyFilter);
window.addEventListener('load', loadMigrations);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

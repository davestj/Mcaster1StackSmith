<?php
/**
 * BIND9 Health — live SOA-drift dashboard for the authoritative cluster.
 *
 * Renders aggregate counters (total / in-sync / drift / unreachable) plus a
 * per-zone table with serial comparison between ns0 and ns1. Auto-refreshes
 * every 30 seconds. Zone-search filter + drift-only toggle. Each ns card
 * shows version/uptime/zones-loaded/workers from /dns/health.
 *
 * Endpoints:
 *   GET /dns/health        (per-server: version, uptime, zones loaded, etc.)
 *   GET /dns/serial-check  (per-zone: ns0_serial, ns1_serial, in_sync)
 *
 * Drift is calculated client-side from the serial-check return value.
 */

$page_id    = 'cloud-dns';
$page_title = 'BIND Health';

require_once __DIR__ . '/app/inc/bind-shared.php';

bind_handle_ajax([
    'health' => function (array $p, array $u): array {
        return [
            'ok'         => true,
            'health'     => bind_agent('/dns/health'),
            'serials'    => bind_agent('/dns/serial-check'),
            'ns1_health' => bind_agent('/dns/health', 'GET', null, 'us-east'),
            'fetched_at' => gmdate('c'),
        ];
    },
]);

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<style>
.bh-tiles { display:grid; grid-template-columns:repeat(4,1fr); gap:.85rem; margin-bottom:1rem; }
.bh-tile { background:var(--surface,#fff); border:1px solid var(--border-light,#e2e8f0); border-radius:10px; padding:.85rem 1rem; }
.bh-tile .label { font-size:.72rem; text-transform:uppercase; letter-spacing:.05em; color:var(--text-secondary,#6b7280); margin-bottom:.3rem; }
.bh-tile .num { font-family:var(--mono,monospace); font-weight:700; font-size:1.7rem; line-height:1; }
.bh-tile.ok    .num { color:#16a34a; }
.bh-tile.drift .num { color:#dc2626; }
.bh-tile.warn  .num { color:#d97706; }
.bh-grid-2 { display:grid; grid-template-columns:1fr 1fr; gap:.85rem; margin-bottom:1rem; }
.bh-ns-card .card-header { font-weight:600; }
.bh-ns-card .ns-meta td { padding:.25rem .35rem; font-size:.82rem; }
.bh-ns-card .ns-meta td.k { color:var(--text-secondary,#6b7280); width:42%; }
.bh-controls { display:flex; gap:.65rem; align-items:center; flex-wrap:wrap; }
.bh-controls .countdown { color:var(--text-secondary,#6b7280); font-size:.82rem; font-family:var(--mono,monospace); }
.bh-table { width:100%; border-collapse:collapse; font-size:.86rem; }
.bh-table th, .bh-table td { padding:.5rem .65rem; border-bottom:1px solid var(--border-light,#e2e8f0); }
.bh-table thead th { background:var(--surface-2,#f8fafc); text-align:left; font-weight:600; font-size:.78rem; text-transform:uppercase; letter-spacing:.05em; color:var(--text-secondary,#6b7280); }
.bh-table tr:hover td { background:#f8fafc; }
.bh-table .serial { font-family:var(--mono,monospace); font-size:.78rem; }
.bh-table .row-drift td { background:#fef2f2; }
.banner { display:none; padding:.85rem 1rem; border-radius:10px; font-weight:600; margin-bottom:1rem; }
.banner.drift { background:#fef2f2; border:1px solid #fecaca; color:#991b1b; }
.banner.unreachable { background:#fffbeb; border:1px solid #fed7aa; color:#92400e; }
.bh-search { padding:.45rem .7rem; border:1px solid var(--border-light,#e2e8f0); border-radius:8px; font-size:.86rem; min-width:240px; }
.toggle { display:inline-flex; align-items:center; gap:.4rem; font-size:.85rem; cursor:pointer; }
.toggle input { margin:0; }
</style>

<main style="padding:1rem;max-width:1400px;margin:0 auto">

<?php bind_page_header(
    'BIND Health',
    'Live serial-drift dashboard across the authoritative cluster (ns0 + ns1). Auto-refreshes every 30s.',
    $icons['health']
); ?>

<div id="banner-drift" class="banner drift"></div>
<div id="banner-unreach" class="banner unreachable"></div>

<!-- Aggregate tiles -->
<div class="bh-tiles">
    <div class="bh-tile" id="t-total">
        <div class="label">Zones</div>
        <div class="num" id="n-total">—</div>
    </div>
    <div class="bh-tile ok" id="t-sync">
        <div class="label">In sync</div>
        <div class="num" id="n-sync">—</div>
    </div>
    <div class="bh-tile drift" id="t-drift">
        <div class="label">Drift</div>
        <div class="num" id="n-drift">—</div>
    </div>
    <div class="bh-tile warn" id="t-unreach">
        <div class="label">Unreachable</div>
        <div class="num" id="n-unreach">—</div>
    </div>
</div>

<!-- ns0 / ns1 panels -->
<div class="bh-grid-2">
    <div class="card bh-ns-card">
        <div class="card-header">ns0.mcaster1.net &nbsp;·&nbsp; <code>15.204.91.208</code></div>
        <div id="ns0-body" style="padding:.75rem">Loading…</div>
    </div>
    <div class="card bh-ns-card">
        <div class="card-header">ns1.mcaster1.net &nbsp;·&nbsp; <code>135.148.27.174</code></div>
        <div id="ns1-body" style="padding:.75rem">Loading…</div>
    </div>
</div>

<!-- Per-zone drift table -->
<div class="card">
    <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.65rem">
        <span>Per-Zone Serial Drift</span>
        <div class="bh-controls">
            <input id="zone-search" type="search" class="bh-search" placeholder="Filter zones…">
            <label class="toggle"><input id="drift-only" type="checkbox"> Drift only</label>
            <span class="countdown" id="countdown"></span>
            <button class="ec2-btn ec2-btn-sm" onclick="loadHealth()">Refresh now</button>
        </div>
    </div>
    <table class="bh-table">
        <thead><tr>
            <th>Zone</th>
            <th>ns0 Serial</th>
            <th>ns1 Serial</th>
            <th>Status</th>
            <th></th>
        </tr></thead>
        <tbody id="serials"><tr><td colspan="5" style="text-align:center;padding:1.5rem">Loading…</td></tr></tbody>
    </table>
</div>

</main>

<script>
const REFRESH_MS = 30000;
let countdownTimer = null;
let lastZoneData = [];

async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false,error:e.message}; }
}
function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

function renderNs(el, h){
    if (!h){ el.innerHTML = '<span style="color:#dc2626;font-weight:600">unreachable</span>'; return; }
    const fields = [
        ['version', 'BIND'],
        ['uptime', 'Uptime'],
        ['zones_loaded', 'Zones loaded'],
        ['workers', 'Worker threads'],
        ['memory', 'Memory'],
        ['config_ok', 'config_ok'],
        ['running', 'Running'],
    ];
    let html = '<table class="ns-meta">';
    fields.forEach(([k,label]) => {
        if (h[k] !== undefined) html += '<tr><td class="k">' + esc(label) + '</td><td>' + esc(h[k]) + '</td></tr>';
    });
    html += '</table>';
    el.innerHTML = html;
}

function applyFilter() {
    const q = (document.getElementById('zone-search').value || '').toLowerCase().trim();
    const driftOnly = document.getElementById('drift-only').checked;
    const tbody = document.getElementById('serials');
    if (!Array.isArray(lastZoneData) || lastZoneData.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:1.5rem"><em>No zone data</em></td></tr>';
        return;
    }
    const rows = lastZoneData.filter(z => {
        if (q && !(z.domain || '').toLowerCase().includes(q)) return false;
        if (driftOnly && z.in_sync === true) return false;
        return true;
    });
    if (rows.length === 0){
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:1.5rem"><em>No zones match the filter</em></td></tr>';
        return;
    }
    let html = '';
    rows.forEach(z => {
        const ok = z.in_sync === true;
        const ns0Missing = !z.ns0_serial;
        const ns1Missing = !z.ns1_serial;
        const cls = ok ? '' : ' row-drift';
        let badge;
        if (ns0Missing || ns1Missing) badge = '<span class="badge" style="background:#fffbeb;color:#92400e;border:1px solid #fed7aa">unreachable</span>';
        else if (ok)                  badge = '<span class="badge badge-green">in sync</span>';
        else                          badge = '<span class="badge badge-red">drift</span>';
        html += '<tr class="' + cls + '">'
              + '<td><strong>' + esc(z.domain) + '</strong></td>'
              + '<td class="serial">' + esc(z.ns0_serial || '—') + '</td>'
              + '<td class="serial">' + esc(z.ns1_serial || '—') + '</td>'
              + '<td>' + badge + '</td>'
              + '<td><a href="/bind-zone-editor.php?zone=' + encodeURIComponent(z.domain) + '" class="ec2-btn ec2-btn-sm">Edit</a></td>'
              + '</tr>';
    });
    tbody.innerHTML = html;
}

function setCountdown(remaining){
    const el = document.getElementById('countdown');
    el.textContent = 'Auto-refresh in ' + remaining + 's';
}

function startCountdown(){
    if (countdownTimer) clearInterval(countdownTimer);
    let remaining = Math.floor(REFRESH_MS / 1000);
    setCountdown(remaining);
    countdownTimer = setInterval(() => {
        remaining -= 1;
        if (remaining <= 0){
            clearInterval(countdownTimer);
            loadHealth();
            return;
        }
        setCountdown(remaining);
    }, 1000);
}

async function loadHealth(){
    const r = await dnsPost('health');

    renderNs(document.getElementById('ns0-body'), r.health);
    renderNs(document.getElementById('ns1-body'), r.ns1_health);

    const serials = (r.serials && (r.serials.zones || r.serials)) || [];
    lastZoneData = Array.isArray(serials) ? serials : [];

    const total      = lastZoneData.length;
    const inSync     = lastZoneData.filter(z => z.in_sync === true).length;
    const unreach    = lastZoneData.filter(z => !z.ns0_serial || !z.ns1_serial).length;
    const drift      = lastZoneData.filter(z => z.in_sync === false && z.ns0_serial && z.ns1_serial).length;

    document.getElementById('n-total').textContent   = total;
    document.getElementById('n-sync').textContent    = inSync;
    document.getElementById('n-drift').textContent   = drift;
    document.getElementById('n-unreach').textContent = unreach;

    const driftBanner   = document.getElementById('banner-drift');
    const unreachBanner = document.getElementById('banner-unreach');
    if (drift > 0){
        const names = lastZoneData.filter(z => z.in_sync === false && z.ns0_serial && z.ns1_serial).map(z => z.domain).join(', ');
        driftBanner.textContent = '⚠ ' + drift + ' zone(s) drifting between ns0 and ns1: ' + names;
        driftBanner.style.display = 'block';
    } else {
        driftBanner.style.display = 'none';
    }
    if (unreach > 0){
        const names = lastZoneData.filter(z => !z.ns0_serial || !z.ns1_serial).map(z => z.domain).join(', ');
        unreachBanner.textContent = '⚠ ' + unreach + ' zone(s) unreachable on at least one nameserver: ' + names;
        unreachBanner.style.display = 'block';
    } else {
        unreachBanner.style.display = 'none';
    }

    applyFilter();
    startCountdown();
}

document.getElementById('zone-search').addEventListener('input', applyFilter);
document.getElementById('drift-only').addEventListener('change', applyFilter);

window.addEventListener('load', loadHealth);
window.addEventListener('beforeunload', () => { if (countdownTimer) clearInterval(countdownTimer); });
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

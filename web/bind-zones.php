<?php
/**
 * BIND9 Zones — card grid view of every zone the primary owns.
 *
 * Phase 2 wiring complete. Hits the existing /dns/zones agent endpoint
 * (already provided by agent-public/dns.go) plus the new /dns/serial-check
 * for AXFR sync status.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND Zones';

require_once __DIR__ . '/app/inc/bind-shared.php';

bind_handle_ajax([
    'zones' => function (array $p, array $u): array {
        $data = bind_agent('/dns/zones');
        $zones = [];
        if (is_array($data)) {
            $zones = $data['zones'] ?? (isset($data[0]) ? $data : []);
        }
        return ['ok' => true, 'zones' => $zones];
    },
    'serial_check' => function (array $p, array $u): array {
        $data = bind_agent('/dns/serial-check');
        return ['ok' => true, 'data' => $data];
    },
]);

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<?php bind_page_header(
    'BIND Zones',
    'Authoritative zones served by ns0.mcaster1.net (15.204.91.208). Click any card to open the zone-file editor.',
    $icons['zones']
); ?>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header">
    <span>Zones <span id="zone-count" style="color:var(--text-light);font-weight:400;font-size:.82rem"></span></span>
    <div style="display:flex;gap:.4rem">
      <input type="search" id="zone-filter" class="ec2-input" placeholder="Filter zones…" style="width:220px;font-size:.82rem">
      <button class="ec2-btn ec2-btn-sm" onclick="loadBindZones()">Refresh</button>
      <a class="ec2-btn ec2-btn-sm ec2-btn-primary" href="/bind-zone-new.php">New Zone</a>
    </div>
  </div>
  <div id="zones-cards" style="padding:1rem;display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:.85rem">
    <p class="ec2-loading">Loading zones...</p>
  </div>
</div>

</main>

<script>
const zoneIconSvg = <?= json_encode($icons['zones']) ?>;
let _bindZones = [];
let _bindSerial = {};

function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

async function dnsPost(action, body){
    const fd = new FormData();
    fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try {
        const r = await fetch(window.location.pathname, { method:'POST', body:fd, credentials:'same-origin' });
        return await r.json();
    } catch (e) { return { ok:false, error:e.message }; }
}

function syncBadge(zone){
    const s = _bindSerial[zone];
    if (!s) return '<span class="badge badge-gray">unknown</span>';
    if (s.in_sync) return '<span class="badge badge-green">in sync</span>';
    return '<span class="badge badge-red">drift</span>';
}

function renderZones(){
    const filter = (document.getElementById('zone-filter').value || '').toLowerCase();
    const list = _bindZones.filter(z => !filter || (z.domain||z.name||'').toLowerCase().includes(filter));
    document.getElementById('zone-count').textContent = '(' + list.length + (filter ? ' / ' + _bindZones.length : '') + ')';

    if (list.length === 0){
        document.getElementById('zones-cards').innerHTML = '<p class="ec2-empty" style="grid-column:1/-1">No zones found.</p>';
        return;
    }

    let html = '';
    list.forEach(z => {
        const domain = z.domain || z.name || '';
        const ztype  = z.type || 'master';
        const serial = z.serial || '—';
        const recs   = z.record_count != null ? z.record_count : (z.records || '—');
        const typeBadge = (ztype === 'master' || ztype === 'primary')
            ? '<span class="badge badge-blue">primary</span>'
            : (ztype === 'slave' || ztype === 'secondary')
                ? '<span class="badge badge-purple">secondary</span>'
                : '<span class="badge badge-gray">' + esc(ztype) + '</span>';

        html += '<a class="bind-card" href="/bind-zone-editor.php?zone=' + encodeURIComponent(domain) + '"'
              + ' style="display:block;padding:.85rem;border:1px solid var(--border-light, #e5e7eb);border-radius:10px;background:var(--bg-card, #fff);text-decoration:none;color:inherit;transition:transform .12s ease,box-shadow .12s ease"'
              + ' onmouseover="this.style.transform=\'translateY(-2px)\';this.style.boxShadow=\'0 6px 18px rgba(0,0,0,.08)\'"'
              + ' onmouseout="this.style.transform=\'\';this.style.boxShadow=\'\'">'
              + '<div style="display:flex;align-items:center;gap:.75rem;margin-bottom:.5rem">'
              + '<div style="flex:0 0 48px">' + zoneIconSvg.replace(/width="64"/,'width="48"').replace(/height="64"/,'height="48"') + '</div>'
              + '<div style="flex:1;min-width:0">'
              + '<div style="font-weight:700;font-size:.95rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + esc(domain) + '</div>'
              + '<div style="margin-top:.15rem;display:flex;gap:.3rem;flex-wrap:wrap">' + typeBadge + ' ' + syncBadge(domain) + '</div>'
              + '</div></div>'
              + '<table style="width:100%;font-size:.78rem">'
              + '<tr><td style="color:var(--text-secondary)">Serial</td><td style="font-family:var(--mono);text-align:right">' + esc(serial) + '</td></tr>'
              + '<tr><td style="color:var(--text-secondary)">Records</td><td style="text-align:right">' + esc(recs) + '</td></tr>'
              + '</table></a>';
    });
    document.getElementById('zones-cards').innerHTML = html;
}

async function loadBindZones(){
    document.getElementById('zones-cards').innerHTML = '<p class="ec2-loading" style="grid-column:1/-1">Loading zones...</p>';
    const r = await dnsPost('zones');
    _bindZones = (r && r.ok && r.zones) ? r.zones : [];
    // Fetch serial check in parallel — non-blocking
    dnsPost('serial_check').then(s => {
        _bindSerial = {};
        const arr = (s && s.data && (s.data.zones || s.data)) || [];
        if (Array.isArray(arr)) arr.forEach(e => { _bindSerial[e.domain] = e; });
        renderZones();
    });
    renderZones();
}

document.getElementById('zone-filter').addEventListener('input', renderZones);
window.addEventListener('load', loadBindZones);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

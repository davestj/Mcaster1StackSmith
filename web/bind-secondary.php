<?php
/**
 * BIND9 Secondary — list secondary zones on ns1 (us-east) and trigger
 * explicit rndc retransfer per-zone.
 *
 * Phase 4 wiring will deepen this.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND Secondary (ns1)';

require_once __DIR__ . '/app/inc/bind-shared.php';

bind_handle_ajax([
    'list' => function (array $p, array $u): array {
        // Hit ns1 directly to enumerate secondary zone declarations.
        $resp = bind_agent('/dns/zones', 'GET', null, 'us-east');
        return ['ok' => true, 'data' => $resp];
    },
    'retransfer' => function (array $p, array $u): array {
        $zone = bind_validate_zone((string)($p['zone'] ?? ''));
        if (!$zone) return ['ok' => false, 'error' => 'invalid zone'];
        $resp = bind_agent('/dns/zone/transfer', 'POST', ['domain' => $zone], 'us-east');
        return ['ok' => true, 'data' => $resp];
    },
]);

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1300px;margin:0 auto">

<?php bind_page_header(
    'Secondary (ns1)',
    'Zones served by ns1.mcaster1.net (135.148.27.174). AXFR from ns0 via TSIG. Per-zone retransfer trigger.',
    $icons['secondary']
); ?>

<div class="card">
  <div class="card-header"><span>Secondary Zones</span><button class="ec2-btn ec2-btn-sm" onclick="loadSec()">Refresh</button></div>
  <table style="width:100%;font-size:.85rem">
    <thead><tr><th style="text-align:left;padding:.5rem">Domain</th><th>Type</th><th>Serial (ns1)</th><th>Last AXFR</th><th></th></tr></thead>
    <tbody id="sec-tbody"><tr><td colspan="5" style="padding:1rem;text-align:center">Loading…</td></tr></tbody>
  </table>
</div>

</main>

<script>
async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false,error:e.message}; }
}
function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

async function loadSec(){
    const r = await dnsPost('list');
    const data = r.data || {};
    const zones = data.zones || (Array.isArray(data) ? data : []);
    const tbody = document.getElementById('sec-tbody');
    if (!zones.length){ tbody.innerHTML = '<tr><td colspan="5" style="padding:1rem;text-align:center"><em>No zones returned by ns1</em></td></tr>'; return; }
    let html = '';
    zones.forEach(z => {
        const domain = z.domain || z.name;
        const type = z.type || 'slave';
        html += '<tr>'
              + '<td style="padding:.4rem .5rem;font-weight:600">' + esc(domain) + '</td>'
              + '<td>' + esc(type) + '</td>'
              + '<td style="font-family:var(--mono);font-size:.78rem">' + esc(z.serial) + '</td>'
              + '<td>' + esc(z.last_xfer || '—') + '</td>'
              + '<td style="text-align:right"><button class="ec2-btn ec2-btn-sm" onclick="retransfer(\'' + esc(domain) + '\')">Retransfer</button></td>'
              + '</tr>';
    });
    tbody.innerHTML = html;
}

async function retransfer(zone){
    if (!confirm('rndc retransfer ' + zone + ' on ns1?')) return;
    const r = await dnsPost('retransfer', {zone});
    alert(JSON.stringify(r.data || r, null, 2));
    loadSec();
}

window.addEventListener('load', loadSec);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

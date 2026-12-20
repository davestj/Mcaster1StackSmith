<?php
/**
 * BIND9 DNSSEC — per-zone enable/disable, KSK + ZSK generation, DS export.
 *
 * Phase 4 wiring will land here. Scaffold pulls the zone list so Dave can
 * pick a target without the agent yet implementing the dnssec endpoints.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND DNSSEC';

require_once __DIR__ . '/app/inc/bind-shared.php';

bind_handle_ajax([
    'zones' => function (array $p, array $u): array {
        $data = bind_agent('/dns/zones');
        $zones = is_array($data) ? ($data['zones'] ?? $data) : [];
        return ['ok' => true, 'zones' => $zones];
    },
    'status' => function (array $p, array $u): array {
        $zone = bind_validate_zone((string)($p['zone'] ?? ''));
        if (!$zone) return ['ok' => false, 'error' => 'invalid zone'];
        $resp = bind_agent('/dns/dnssec/status?zone=' . urlencode($zone));
        return ['ok' => true, 'data' => $resp];
    },
]);

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();
$zone = isset($_GET['zone']) ? htmlspecialchars((string)$_GET['zone'], ENT_QUOTES) : '';
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1100px;margin:0 auto">

<?php bind_page_header(
    'DNSSEC',
    'Per-zone DNSSEC: KSK + ZSK key generation, inline-signing, DS record export for registrar.',
    $icons['dnssec']
); ?>

<?php bind_phase_card(4,
    'Generate KSK + ZSK with dnssec-keygen, set inline-signing yes + auto-dnssec maintain, rndc loadkeys, then surface DS for registrar copy-paste.',
    ['/api/dns/v1/bind/dnssec/status (GET)', '/api/dns/v1/bind/dnssec/enable (POST)', '/api/dns/v1/bind/dnssec/disable (POST)', '/api/dns/v1/bind/dnssec/ds (GET)']
); ?>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header" style="display:flex;gap:.5rem;align-items:center">
    <span>Zone:</span>
    <select id="z" class="ec2-input" style="min-width:280px" onchange="loadStatus()"><option value="">— Select —</option></select>
    <span id="status-line" style="margin-left:auto;font-size:.82rem;color:var(--text-secondary)"></span>
  </div>
</div>

<div class="card">
  <div class="card-header"><span>DNSSEC State</span></div>
  <div id="dnssec-body" style="padding:1rem;font-size:.86rem"><em>Pick a zone to inspect.</em></div>
</div>

</main>

<script>
const PRESELECT = <?= json_encode($zone) ?>;
async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false,error:e.message}; }
}
function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

async function loadZones(){
    const r = await dnsPost('zones');
    const sel = document.getElementById('z');
    let html = '<option value="">— Select —</option>';
    (r.zones || []).forEach(z => {
        const n = z.domain || z.name;
        if (n) html += '<option value="' + esc(n) + '">' + esc(n) + '</option>';
    });
    sel.innerHTML = html;
    if (PRESELECT) { sel.value = PRESELECT; loadStatus(); }
}

async function loadStatus(){
    const z = document.getElementById('z').value;
    if (!z){ document.getElementById('dnssec-body').innerHTML = '<em>Pick a zone</em>'; return; }
    document.getElementById('dnssec-body').innerHTML = '<p class="ec2-loading">Loading status…</p>';
    const r = await dnsPost('status', {zone: z});
    const d = r.data || {};
    if (d.error) {
        document.getElementById('dnssec-body').innerHTML =
            '<p>DNSSEC backend not yet wired (Phase 4). Once landed this page will show:</p>'
          + '<ul><li>Enabled / disabled badge</li><li>KSK + ZSK key IDs</li><li>Inline-signing state</li>'
          + '<li>DS record (copy to registrar)</li><li>Re-sign / rollover actions</li></ul>'
          + '<pre style="background:var(--bg-accent);padding:.6rem;font-size:.74rem">' + esc(JSON.stringify(d, null, 2)) + '</pre>';
        return;
    }
    document.getElementById('dnssec-body').innerHTML = '<pre style="background:var(--bg-accent);padding:.75rem;font-size:.78rem">' + esc(JSON.stringify(d, null, 2)) + '</pre>';
}

window.addEventListener('load', loadZones);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

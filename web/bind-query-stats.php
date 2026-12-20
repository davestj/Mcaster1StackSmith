<?php
/**
 * BIND9 Query Statistics — graphs from rndc stats.
 *
 * Phase 5 wiring will land here. Scaffold pulls existing /dns/stats and
 * draws the charts; richer per-zone xfer counts arrive in Phase 5.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND Query Stats';

require_once __DIR__ . '/app/inc/bind-shared.php';

bind_handle_ajax([
    'stats' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/stats');
        return ['ok' => true, 'data' => $resp];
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
    'Query Statistics',
    'Parsed rndc stats: query rates, response codes, cache, per-zone xfer counts.',
    $icons['stats']
); ?>

<?php bind_phase_card(5,
    'Charts driven from /dns/stats with the existing Chart.js bundle. Phase 5 adds per-zone xferin/xferout.',
    ['/api/dns/v1/bind/stats (GET)']
); ?>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem">
  <div class="card">
    <div class="card-header">Query Types</div>
    <div style="padding:.75rem;height:300px"><canvas id="c-types"></canvas></div>
  </div>
  <div class="card">
    <div class="card-header">Response Codes</div>
    <div style="padding:.75rem;height:300px"><canvas id="c-rcodes"></canvas></div>
  </div>
</div>

<div class="card" style="margin-top:1rem">
  <div class="card-header"><span>Raw Stats</span><button class="ec2-btn ec2-btn-sm" onclick="loadStats()">Refresh</button></div>
  <pre id="raw" style="margin:0;padding:.75rem;font-size:.74rem;background:var(--bg-accent);max-height:400px;overflow:auto">Loading...</pre>
</div>

</main>

<script>
async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false,error:e.message}; }
}

let _types, _rcodes;
async function loadStats(){
    const r = await dnsPost('stats');
    const d = r.data || {};
    document.getElementById('raw').textContent = d.raw || JSON.stringify(d, null, 2);

    const types = d.query_types || d.types || {};
    const rcodes = d.rcodes || d.response_codes || {};

    function asPie(canvas, ds, prev){
        if (prev) prev.destroy();
        const labels = Object.keys(ds);
        const values = labels.map(k => ds[k]);
        return new Chart(document.getElementById(canvas), {
            type: 'doughnut',
            data: { labels, datasets: [{ data: values }] },
            options: { plugins: { legend: { position: 'right', labels:{boxWidth:10,font:{size:10}}}}, maintainAspectRatio:false }
        });
    }

    if (Object.keys(types).length) _types = asPie('c-types', types, _types);
    if (Object.keys(rcodes).length) _rcodes = asPie('c-rcodes', rcodes, _rcodes);
}

window.addEventListener('load', loadStats);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

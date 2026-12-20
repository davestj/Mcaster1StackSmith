<?php
/**
 * BIND9 Logging — query log, general log, xfer log tail with live mode.
 *
 * Phase 5 wiring will land here. Scaffold renders the channel selector and
 * stub fetches.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND Logs';

require_once __DIR__ . '/app/inc/bind-shared.php';

bind_handle_ajax([
    'tail' => function (array $p, array $u): array {
        $channel = (string)($p['channel'] ?? 'query');
        $allowed = ['query','general','xfer'];
        if (!in_array($channel, $allowed, true)) return ['ok' => false, 'error' => 'invalid channel'];
        $lines = (int)($p['lines'] ?? 200);
        if ($lines < 10 || $lines > 2000) $lines = 200;
        $resp = bind_agent('/dns/log/tail?channel=' . urlencode($channel) . '&lines=' . $lines);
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
    'BIND Logs',
    'Tail-style live view of named query, general, and zone-transfer channels.',
    $icons['logs']
); ?>

<?php bind_phase_card(5,
    'Tail query / general / xfer channels with live refresh. Channel config read from named.conf.options logging block.',
    ['/api/dns/v1/bind/log/tail (GET)']
); ?>

<div class="card">
  <div class="card-header" style="display:flex;gap:.5rem;align-items:center">
    <span>Channel:</span>
    <select id="ch" class="ec2-input" onchange="loadLog()" style="width:160px">
      <option value="query">query</option>
      <option value="general">general</option>
      <option value="xfer">xfer</option>
    </select>
    <label style="font-size:.82rem">Lines: <input type="number" id="lines" class="ec2-input" value="200" min="10" max="2000" style="width:90px"></label>
    <button class="ec2-btn ec2-btn-sm" onclick="loadLog()">Refresh</button>
    <label style="font-size:.82rem;display:flex;align-items:center;gap:.3rem"><input type="checkbox" id="live" onchange="toggleLive()"> Live (5s)</label>
    <span id="log-meta" style="margin-left:auto;font-size:.78rem;color:var(--text-secondary)"></span>
  </div>
  <pre id="log-body" style="margin:0;padding:.75rem;font-size:.74rem;background:var(--bg-accent);max-height:640px;overflow:auto;font-family:var(--mono)">Loading log...</pre>
</div>

</main>

<script>
let _liveTimer = null;
async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false,error:e.message}; }
}
function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

async function loadLog(){
    const channel = document.getElementById('ch').value;
    const lines = document.getElementById('lines').value;
    const r = await dnsPost('tail', {channel, lines});
    const d = r.data || {};
    if (d.error){
        document.getElementById('log-body').textContent = 'Backend not yet wired (Phase 5). ' + d.error;
        return;
    }
    const text = (d.lines && Array.isArray(d.lines)) ? d.lines.join('\n') : (d.output || JSON.stringify(d, null, 2));
    document.getElementById('log-body').textContent = text;
    document.getElementById('log-meta').textContent = (d.path ? d.path + ' · ' : '') + (d.lines ? d.lines.length + ' lines' : '');
    document.getElementById('log-body').scrollTop = document.getElementById('log-body').scrollHeight;
}

function toggleLive(){
    if (_liveTimer){ clearInterval(_liveTimer); _liveTimer = null; }
    if (document.getElementById('live').checked) _liveTimer = setInterval(loadLog, 5000);
}

window.addEventListener('load', loadLog);
window.addEventListener('beforeunload', () => { if (_liveTimer) clearInterval(_liveTimer); });
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

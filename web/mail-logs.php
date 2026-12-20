<?php
$page_id = 'mail-logs'; $page_title = 'MC1 Mail — Logs';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/mail-agent.php';
    mailRequireAuthAjax();
    header('Content-Type: application/json');
    $a = $_POST['action'];
    switch ($a) {
        case 'tail':
            $lines  = max(1, min(2000, (int)($_POST['lines'] ?? 200)));
            $filter = trim($_POST['filter'] ?? '');
            $log    = $_POST['log'] ?? 'mail';
            $qs = 'lines=' . $lines . '&log=' . urlencode($log);
            if ($filter !== '') $qs .= '&filter=' . urlencode($filter);
            echo json_encode(mailAgent('/mail/logs?' . $qs) ?: ['error' => 'Agent unreachable or /mail/logs not implemented']);
            break;
        default:
            echo json_encode(['error' => 'Unknown action']);
    }
    exit;
}

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/mail-agent.php';
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-comms.php'; ?>
<main class="ec2-main" style="padding:1rem">

<?= mailSubNav('mail-logs') ?>

<div class="page-header">
    <h1>Mail Logs</h1>
    <p>Live tail of <code>/var/log/mail.log</code> on mc1-mail (Postfix + Dovecot + Rspamd).</p>
</div>

<div class="card" style="margin-bottom:1rem">
    <div class="card-header"><span>Controls</span></div>
    <div style="padding:.75rem;display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
        <div>
            <label style="display:block;font-size:.78rem;font-weight:600;color:var(--text-secondary);margin-bottom:.2rem">Source</label>
            <select id="log-src" class="ec2-input" style="width:160px">
                <option value="mail">mail.log</option>
                <option value="postfix">postfix</option>
                <option value="dovecot">dovecot</option>
                <option value="rspamd">rspamd</option>
            </select>
        </div>
        <div>
            <label style="display:block;font-size:.78rem;font-weight:600;color:var(--text-secondary);margin-bottom:.2rem">Lines</label>
            <input type="number" id="log-lines" class="ec2-input" value="200" min="1" max="2000" style="width:120px">
        </div>
        <div style="flex:1;min-width:240px">
            <label style="display:block;font-size:.78rem;font-weight:600;color:var(--text-secondary);margin-bottom:.2rem">Filter (substring)</label>
            <input type="text" id="log-filter" class="ec2-input" placeholder="e.g. reject, dovecot, queued as">
        </div>
        <button class="ec2-btn ec2-btn-primary" onclick="loadLogs()">Tail</button>
        <label style="display:flex;align-items:center;gap:.3rem;font-size:.82rem;color:var(--text-secondary)">
            <input type="checkbox" id="log-auto"> Auto-refresh (5s)
        </label>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <span>Output <span style="color:var(--text-light);font-weight:400;font-size:.78rem" id="log-meta">--</span></span>
        <button class="ec2-btn ec2-btn-sm" onclick="loadLogs()">Refresh</button>
    </div>
    <pre id="log-output" style="max-height:600px;overflow-y:auto;padding:.75rem;font-size:.72rem;line-height:1.5;background:#0b1220;color:#cdd9e5;margin:0;white-space:pre-wrap;word-break:break-all">Click Tail.</pre>
</div>

<script>
function api(action,body){var p='action='+encodeURIComponent(action);if(body)p+='&'+new URLSearchParams(body).toString();return fetch('mail-logs.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},credentials:'same-origin',body:p}).then(function(r){return r.json();}).catch(function(){return {error:'Network error'};});}

var autoTimer = null;
function loadLogs(){
    var src=document.getElementById('log-src').value;
    var lines=document.getElementById('log-lines').value;
    var filter=document.getElementById('log-filter').value;
    var el=document.getElementById('log-output'),meta=document.getElementById('log-meta');
    api('tail',{log:src,lines:lines,filter:filter}).then(function(d){
        if(!d || d.error){el.textContent='(unavailable: '+(d?.error||'no data')+')';meta.textContent='';return;}
        var text='';
        if(typeof d.log==='string')text=d.log;
        else if(Array.isArray(d.lines))text=d.lines.join('\n');
        else if(typeof d.lines==='string')text=d.lines;
        else if(typeof d.output==='string')text=d.output;
        else text=JSON.stringify(d, null, 2);
        el.textContent=text||'(empty)';
        el.scrollTop=el.scrollHeight;
        meta.textContent='lines:'+(text?text.split('\n').length:0)+(d.path?(' · '+d.path):'')+(d.truncated?' · truncated':'');
    });
}

document.getElementById('log-auto').addEventListener('change', function(e){
    if (autoTimer) { clearInterval(autoTimer); autoTimer = null; }
    if (e.target.checked) {
        loadLogs();
        autoTimer = setInterval(loadLogs, 5000);
    }
});
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

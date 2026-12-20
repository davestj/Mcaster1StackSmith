<?php
$page_id = 'mail-spam'; $page_title = 'MC1 Mail — Spam (Rspamd)';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/mail-agent.php';
    mailRequireAuthAjax();
    header('Content-Type: application/json');
    $a = $_POST['action'];
    switch ($a) {
        case 'status':
            echo json_encode(mailAgent('/mail/spam') ?: ['error' => 'Agent unreachable or /mail/spam not implemented']);
            break;
        case 'history':
            echo json_encode(mailAgent('/mail/spam/history') ?: ['error' => 'Agent unreachable or /mail/spam/history not implemented']);
            break;
        case 'service_action':
            $cmd = $_POST['cmd'] ?? '';
            if (!in_array($cmd, ['start','stop','restart','reload'], true)) { echo json_encode(['error' => 'invalid action']); break; }
            echo json_encode(mailAgent('/mail/service/action', 'POST', ['service' => 'rspamd', 'action' => $cmd]) ?: ['error' => 'Agent unreachable']);
            break;
        default:
            echo json_encode(['error' => 'Unknown action']);
    }
    exit;
}

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/mail-agent.php';

$status = mailAgent('/mail/status');
$rspamd_active = ($status['services']['rspamd'] ?? 'unknown') === 'active';
$spam = mailAgent('/mail/spam');
$spamErr = (is_array($spam) && isset($spam['error'])) ? $spam['error'] : null;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-comms.php'; ?>
<main class="ec2-main" style="padding:1rem">

<?= mailSubNav('mail-spam') ?>

<div class="page-header">
    <h1>Spam — Rspamd</h1>
    <p>Live status of the Rspamd content filter integrated with Postfix on mc1-mail.</p>
</div>

<div class="grid-3" style="margin-bottom:1.25rem">
    <div class="stat-card">
        <div class="stat-value" style="font-size:1.2rem"><span class="badge <?= $rspamd_active ? 'badge-green' : 'badge-red' ?>"><?= h($status['services']['rspamd'] ?? 'unknown') ?></span></div>
        <div class="stat-label">Service Status</div>
        <div style="margin-top:.5rem;display:flex;gap:.25rem;justify-content:center">
            <button class="ec2-btn ec2-btn-sm" onclick="rspamdAction('start')">Start</button>
            <button class="ec2-btn ec2-btn-sm" onclick="rspamdAction('stop')">Stop</button>
            <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="rspamdAction('restart')">Restart</button>
            <button class="ec2-btn ec2-btn-sm" onclick="rspamdAction('reload')">Reload</button>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-value" id="rs-scanned">--</div>
        <div class="stat-label">Messages Scanned</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" id="rs-rejected">--</div>
        <div class="stat-label">Rejected (spam)</div>
    </div>
</div>

<div class="card" style="margin-bottom:1.25rem">
    <div class="card-header">
        <span>Live Scan Stats</span>
        <button class="ec2-btn ec2-btn-sm" onclick="loadStats()">Refresh</button>
    </div>
    <div style="padding:.75rem">
        <?php if ($spamErr): ?>
            <div style="color:var(--red);font-size:.82rem"><strong>Agent error:</strong> <?= h($spamErr) ?></div>
        <?php endif; ?>
        <table class="data-table" id="spam-stats-table">
            <tbody id="spam-stats-tbody">
                <?php if (is_array($spam) && !$spamErr):
                    foreach ($spam as $k => $v):
                        if (is_scalar($v)): ?>
                <tr>
                    <td style="width:240px;font-weight:600;font-size:.82rem;color:var(--text-secondary)"><?= h($k) ?></td>
                    <td style="font-family:var(--mono);font-size:.82rem"><?= h((string)$v) ?></td>
                </tr>
                <?php endif; endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <span>Recent Scan History</span>
        <button class="ec2-btn ec2-btn-sm" onclick="loadHistory()">Refresh</button>
    </div>
    <div class="ec2-grid-container" id="hist-table">
        <div class="ec2-empty"><p>Click Refresh to load.</p></div>
    </div>
</div>

<script>
function esc(s){var d=document.createElement('div');d.textContent=s||'';return d.innerHTML;}
function api(action,body){var p='action='+encodeURIComponent(action);if(body)p+='&'+new URLSearchParams(body).toString();return fetch('mail-spam.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},credentials:'same-origin',body:p}).then(function(r){return r.json();}).catch(function(){return {error:'Network error'};});}

function rspamdAction(cmd){
    if(cmd==='stop' && !confirm('Stop rspamd?'))return;
    api('service_action',{cmd:cmd}).then(function(d){
        if(d && !d.error){if(typeof ssToast==='function')ssToast('rspamd '+cmd+' OK','success');setTimeout(function(){location.reload();},900);}
        else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');
    });
}

function loadStats(){
    api('status').then(function(d){
        if(!d || d.error){if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');return;}
        var t=document.getElementById('spam-stats-tbody'),h='';
        Object.keys(d).forEach(function(k){
            if(typeof d[k]==='string' || typeof d[k]==='number'){
                h+='<tr><td style="width:240px;font-weight:600;font-size:.82rem;color:var(--text-secondary)">'+esc(k)+'</td><td style="font-family:var(--mono);font-size:.82rem">'+esc(d[k])+'</td></tr>';
            }
        });
        t.innerHTML=h;
        if(typeof d.scanned!=='undefined')document.getElementById('rs-scanned').textContent=d.scanned;
        if(typeof d.rejected!=='undefined')document.getElementById('rs-rejected').textContent=d.rejected;
    });
}

function loadHistory(){
    var el=document.getElementById('hist-table');
    el.innerHTML='<div class="ec2-empty"><p>Loading…</p></div>';
    api('history').then(function(d){
        if(!d){el.innerHTML='<div class="ec2-empty"><p>No data.</p></div>';return;}
        if(d.error){el.innerHTML='<div class="ec2-empty"><p>'+esc(d.error)+'</p></div>';return;}
        var rows=Array.isArray(d)?d:(d.rows||d.history||[]);
        if(!rows.length){el.innerHTML='<div class="ec2-empty"><p>No scan history available.</p></div>';return;}
        var h='<table class="ec2-grid"><thead><tr><th>Time</th><th>Sender</th><th>Recipient</th><th>Score</th><th>Action</th></tr></thead><tbody>';
        rows.forEach(function(r){
            var sc=r.score||r.spam_score||'',act=r.action||'',cls=(act==='reject'||act==='soft reject')?'badge-red':(act==='add header'||act==='greylist')?'badge-yellow':'badge-green';
            h+='<tr><td style="font-size:.78rem">'+esc(r.time||r.ts||'')+'</td><td style="font-size:.78rem">'+esc(r.sender||r.from||'')+'</td><td style="font-size:.78rem">'+esc(r.recipient||r.rcpt||'')+'</td><td>'+esc(sc)+'</td><td><span class="badge '+cls+'">'+esc(act||'-')+'</span></td></tr>';
        });
        el.innerHTML=h+'</tbody></table>';
    });
}

window.addEventListener('load', loadStats);
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

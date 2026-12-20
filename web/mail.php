<?php
$page_id = 'mail'; $page_title = 'MC1 Mail — Overview';

/* ── AJAX handler MUST run before ANY HTML output ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/mail-agent.php';
    mailRequireAuthAjax();
    header('Content-Type: application/json');
    $a = $_POST['action'];
    switch ($a) {
        case 'refresh_status':
            echo json_encode(mailAgent('/mail/status') ?: ['error' => 'Agent unreachable']);
            break;
        case 'refresh_logs':
            $lines = max(1, min(500, (int)($_POST['lines'] ?? 50)));
            echo json_encode(mailAgent('/mail/logs?lines=' . $lines) ?: ['error' => 'Agent unreachable or /mail/logs not implemented']);
            break;
        case 'service_action':
            $svc = $_POST['service'] ?? '';
            $cmd = $_POST['cmd'] ?? '';
            if (!in_array($svc, ['postfix','dovecot','rspamd'], true) || !in_array($cmd, ['start','stop','restart','reload'], true)) {
                echo json_encode(['error' => 'Invalid service or action']); break;
            }
            echo json_encode(mailAgent('/mail/service/action', 'POST', ['service' => $svc, 'action' => $cmd]) ?: ['error' => 'Agent unreachable']);
            break;
        case 'send_test':
            $from    = trim($_POST['from'] ?? '');
            $to      = trim($_POST['to'] ?? '');
            $subject = trim($_POST['subject'] ?? 'Test from MC1 Mail');
            $body    = trim($_POST['body'] ?? '');
            if (!$from || !$to) { echo json_encode(['ok' => false, 'error' => 'From and To required']); break; }
            $headers = "From: $from\r\nContent-Type: text/plain; charset=UTF-8";
            $sent = @mail($to, $subject, $body, $headers);
            echo json_encode(['ok' => $sent, 'error' => $sent ? null : 'mail() returned false']);
            break;
        case 'ollama_status':
            echo json_encode(mailAgent('/system/ollama') ?: ['error' => 'Agent /system/ollama not implemented']);
            break;
        default:
            echo json_encode(['error' => 'Unknown action']);
    }
    exit;
}

/* ── Normal page render ── */
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/mail-agent.php';

$status = mailAgent('/mail/status');
$svc = $status['services'] ?? [];
$postfix = $svc['postfix'] ?? 'unknown';
$dovecot = $svc['dovecot'] ?? 'unknown';
$rspamd  = $svc['rspamd']  ?? 'unknown';
$qActive   = (int)($status['queue_active']   ?? 0);
$qDeferred = (int)($status['queue_deferred'] ?? 0);
$qHold     = (int)($status['queue_hold']     ?? 0);
$domainCount  = (int)($status['domain_count']  ?? 0);
$mailboxCount = (int)($status['mailbox_count'] ?? 0);
$mailHost = ss_config('mail.homelab_server', 'mc1-mail.bthlcorp.local');

$svcBadge = function(string $s): string {
    $cls = $s === 'active' ? 'badge-green' : ($s === 'unknown' ? 'badge-yellow' : 'badge-red');
    return '<span class="badge ' . $cls . '">' . htmlspecialchars($s) . '</span>';
};
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-comms.php'; ?>
<main class="ec2-main" style="padding:1rem">

<?= mailSubNav('mail') ?>

<div class="page-header">
    <h1>MC1 Mail — Overview</h1>
    <p>Postfix + Dovecot 2.4 + Rspamd &mdash; <code><?= h($mailHost) ?></code> (10.3.3.30)</p>
</div>

<!-- ── Service Status Cards ── -->
<div class="grid-4" style="margin-bottom:1.25rem">
    <div class="stat-card">
        <div class="stat-value" style="font-size:1.2rem" id="b-postfix"><?= $svcBadge($postfix) ?></div>
        <div class="stat-label">Postfix (SMTP :25/:587)</div>
        <div style="margin-top:.5rem;display:flex;gap:.25rem;justify-content:center">
            <button class="ec2-btn ec2-btn-sm" onclick="svcAction('postfix','start')">Start</button>
            <button class="ec2-btn ec2-btn-sm" onclick="svcAction('postfix','stop')">Stop</button>
            <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="svcAction('postfix','restart')">Restart</button>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="font-size:1.2rem" id="b-dovecot"><?= $svcBadge($dovecot) ?></div>
        <div class="stat-label">Dovecot (IMAPS :993)</div>
        <div style="margin-top:.5rem;display:flex;gap:.25rem;justify-content:center">
            <button class="ec2-btn ec2-btn-sm" onclick="svcAction('dovecot','start')">Start</button>
            <button class="ec2-btn ec2-btn-sm" onclick="svcAction('dovecot','stop')">Stop</button>
            <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="svcAction('dovecot','restart')">Restart</button>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="font-size:1.2rem" id="b-rspamd"><?= $svcBadge($rspamd) ?></div>
        <div class="stat-label">Rspamd (:11332)</div>
        <div style="margin-top:.5rem;display:flex;gap:.25rem;justify-content:center">
            <button class="ec2-btn ec2-btn-sm" onclick="svcAction('rspamd','start')">Start</button>
            <button class="ec2-btn ec2-btn-sm" onclick="svcAction('rspamd','stop')">Stop</button>
            <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="svcAction('rspamd','restart')">Restart</button>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-value" id="ollama-status">--</div>
        <div class="stat-label">Ollama (adaptive)</div>
        <div style="font-size:.7rem;color:var(--text-light);margin-top:.4rem" id="ollama-detail">checking...</div>
    </div>
</div>

<!-- ── Quick Stats ── -->
<div class="grid-4" style="margin-bottom:1.25rem">
    <div class="stat-card"><div class="stat-value"><?= $domainCount ?></div><div class="stat-label">Domains</div></div>
    <div class="stat-card"><div class="stat-value"><?= $mailboxCount ?></div><div class="stat-label">Mailboxes</div></div>
    <div class="stat-card"><div class="stat-value"><?= $qActive + $qDeferred + $qHold ?></div><div class="stat-label">Queue Total</div></div>
    <div class="stat-card" style="opacity:.85">
        <div class="stat-value" style="font-size:.95rem;color:var(--text-secondary)">MC1 Webmail</div>
        <div class="stat-label">Phase 2 (in development)</div>
    </div>
</div>

<!-- ── Queue Stats ── -->
<div class="grid-3" style="margin-bottom:1.25rem">
    <div class="stat-card" style="border-left:3px solid #22c55e">
        <div class="stat-value" id="q-active"><?= $qActive ?></div>
        <div class="stat-label">Queue: Active</div>
    </div>
    <div class="stat-card" style="border-left:3px solid #f59e0b">
        <div class="stat-value" id="q-deferred"><?= $qDeferred ?></div>
        <div class="stat-label">Queue: Deferred</div>
    </div>
    <div class="stat-card" style="border-left:3px solid #ef4444">
        <div class="stat-value" id="q-hold"><?= $qHold ?></div>
        <div class="stat-label">Queue: Hold</div>
    </div>
</div>

<!-- ── Action Bar ── -->
<div class="ec2-action-bar" style="margin-bottom:1rem">
    <div class="ec2-action-left">
        <button class="ec2-btn ec2-btn-primary" onclick="openSendModal()">Send Test Email</button>
        <button class="ec2-btn ec2-btn-sm" onclick="refreshAll()">Refresh</button>
    </div>
</div>

<!-- ── Recent Log ── -->
<div class="card">
    <div class="card-header">
        <span>Recent Mail Log</span>
        <button class="ec2-btn ec2-btn-sm" onclick="loadLogs()">Refresh</button>
    </div>
    <pre id="mail-log-output" style="max-height:340px;overflow-y:auto;padding:.75rem;font-size:.72rem;line-height:1.5;background:var(--bg-accent);margin:0;white-space:pre-wrap;word-break:break-all">Loading…</pre>
</div>

<!-- Send Test Email Modal -->
<div id="modal-send" class="ss-modal" style="display:none" onclick="if(event.target===this)closeSendModal()">
    <div class="ss-modal-content" style="max-width:520px">
        <div class="ss-modal-header"><h2>Send Test Email</h2><button class="ss-modal-close" onclick="closeSendModal()">&times;</button></div>
        <form onsubmit="event.preventDefault();sendTest()">
            <div class="ec2-form-row"><label>From <span style="color:var(--red)">*</span></label><input type="email" class="ec2-input" id="s-from" placeholder="postmaster@bthlcorp.local"></div>
            <div class="ec2-form-row"><label>To <span style="color:var(--red)">*</span></label><input type="email" class="ec2-input" id="s-to" placeholder="user@bthlcorp.local"></div>
            <div class="ec2-form-row"><label>Subject</label><input type="text" class="ec2-input" id="s-subject" value="Test from MC1 Mail"></div>
            <div class="ec2-form-row"><label>Body</label><textarea class="ec2-input" id="s-body" rows="5"></textarea></div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Send</button>
                <button type="button" class="ec2-btn" onclick="closeSendModal()">Cancel</button>
                <span id="s-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </form>
    </div>
</div>

<script>
function esc(s){var d=document.createElement('div');d.textContent=s||'';return d.innerHTML;}
function api(action, body){
    var p='action='+encodeURIComponent(action);
    if(body)p+='&'+new URLSearchParams(body).toString();
    return fetch('mail.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},credentials:'same-origin',body:p}).then(function(r){return r.json();}).catch(function(){return {error:'Network error'};});
}
function badge(s){var c=s==='active'?'badge-green':(s==='unknown'?'badge-yellow':'badge-red');return '<span class="badge '+c+'">'+esc(s)+'</span>';}

function svcAction(svc, cmd){
    if(cmd==='stop' && !confirm('Stop '+svc+'? Mail service will be interrupted.'))return;
    if(typeof ssToast==='function') ssToast(cmd+' '+svc+'...', 'info');
    api('service_action',{service:svc,cmd:cmd}).then(function(d){
        if(d && !d.error){if(typeof ssToast==='function')ssToast(svc+' '+cmd+' OK','success');refreshStatus();}
        else if(typeof ssToast==='function') ssToast(d.error||'Failed','error');
    });
}

function refreshStatus(){
    api('refresh_status').then(function(d){
        if(!d || d.error)return;
        var s=d.services||{};
        document.getElementById('b-postfix').innerHTML=badge(s.postfix||'unknown');
        document.getElementById('b-dovecot').innerHTML=badge(s.dovecot||'unknown');
        document.getElementById('b-rspamd').innerHTML=badge(s.rspamd||'unknown');
        document.getElementById('q-active').textContent=d.queue_active||0;
        document.getElementById('q-deferred').textContent=d.queue_deferred||0;
        document.getElementById('q-hold').textContent=d.queue_hold||0;
    });
}

function loadLogs(){
    var el=document.getElementById('mail-log-output');
    el.textContent='Loading…';
    api('refresh_logs',{lines:30}).then(function(d){
        if(d && d.lines){el.textContent=Array.isArray(d.lines)?d.lines.join('\n'):d.lines;}
        else if(d && d.log){el.textContent=d.log;}
        else if(d && d.error){el.textContent='(unavailable: '+d.error+')';}
        else el.textContent='No data.';
    });
}

function refreshAll(){refreshStatus();loadLogs();loadOllama();}

function openSendModal(){document.getElementById('modal-send').style.display='flex';document.getElementById('s-msg').textContent='';}
function closeSendModal(){document.getElementById('modal-send').style.display='none';}
function sendTest(){
    var from=document.getElementById('s-from').value.trim(),to=document.getElementById('s-to').value.trim();
    var subject=document.getElementById('s-subject').value.trim(),body=document.getElementById('s-body').value.trim();
    var m=document.getElementById('s-msg');
    if(!from||!to){m.textContent='From & To required';m.style.color='var(--red)';return;}
    m.textContent='Sending…';m.style.color='var(--text-light)';
    api('send_test',{from:from,to:to,subject:subject,body:body}).then(function(d){
        if(d && d.ok){m.textContent='Sent.';m.style.color='#16a34a';}
        else{m.textContent=(d&&d.error)||'Send failed';m.style.color='var(--red)';}
    });
}

function loadOllama(){
    var v=document.getElementById('ollama-status'),det=document.getElementById('ollama-detail');
    api('ollama_status').then(function(d){
        if(!d || d.error){v.innerHTML='<span class="badge badge-gray">n/a</span>';det.textContent=(d&&d.error)||'unreachable';return;}
        var inst=d.installed||d.ok||false;
        var running=d.running||false;
        v.innerHTML=inst?'<span class="badge '+(running?'badge-green':'badge-yellow')+'">'+(running?'running':'installed')+'</span>':'<span class="badge badge-gray">missing</span>';
        det.textContent=(d.version||d.host||'')+(d.models?(' · '+d.models.length+' models'):'');
    });
}

window.addEventListener('load', function(){loadLogs();loadOllama();});
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

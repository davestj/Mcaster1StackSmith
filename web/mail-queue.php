<?php
$page_id = 'mail-queue'; $page_title = 'MC1 Mail — Queue';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/mail-agent.php';
    mailRequireAuthAjax();
    header('Content-Type: application/json');
    $a = $_POST['action'];
    switch ($a) {
        case 'list':
            echo json_encode(mailAgent('/mail/queue') ?: ['error' => 'Agent unreachable']);
            break;
        case 'flush':
            echo json_encode(mailAgent('/mail/queue/action', 'POST', ['action' => 'flush']) ?: ['error' => 'Agent unreachable']);
            break;
        case 'delete':
            $id = trim($_POST['id'] ?? '');
            if (!$id) { echo json_encode(['error' => 'queue_id required']); break; }
            echo json_encode(mailAgent('/mail/queue/action', 'POST', ['action' => 'delete', 'queue_id' => $id]) ?: ['error' => 'Agent unreachable']);
            break;
        case 'delete_all':
            echo json_encode(mailAgent('/mail/queue/action', 'POST', ['action' => 'delete']) ?: ['error' => 'Agent unreachable']);
            break;
        case 'hold':
            $id = trim($_POST['id'] ?? '');
            if (!$id) { echo json_encode(['error' => 'queue_id required']); break; }
            echo json_encode(mailAgent('/mail/queue/action', 'POST', ['action' => 'hold', 'queue_id' => $id]) ?: ['error' => 'Agent unreachable']);
            break;
        case 'release':
            $id = trim($_POST['id'] ?? '');
            if (!$id) { echo json_encode(['error' => 'queue_id required']); break; }
            echo json_encode(mailAgent('/mail/queue/action', 'POST', ['action' => 'release', 'queue_id' => $id]) ?: ['error' => 'Agent unreachable']);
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
$qActive   = (int)($status['queue_active']   ?? 0);
$qDeferred = (int)($status['queue_deferred'] ?? 0);
$qHold     = (int)($status['queue_hold']     ?? 0);

$qResp   = mailAgent('/mail/queue');
$entries = is_array($qResp) ? ($qResp['entries'] ?? []) : [];
$qErr    = is_array($qResp) ? ($qResp['error'] ?? null) : null;
$qRaw    = is_array($qResp) ? ($qResp['raw'] ?? '') : '';

function fmt_bytes(int $b): string {
    if ($b < 1024) return $b . ' B';
    if ($b < 1024*1024) return round($b/1024, 1) . ' KB';
    return round($b/1024/1024, 1) . ' MB';
}
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-comms.php'; ?>
<main class="ec2-main" style="padding:1rem">

<?= mailSubNav('mail-queue') ?>

<div class="page-header">
    <h1>Mail Queue</h1>
    <p>Live Postfix queue (<code>postqueue -j</code>): inspect, flush, hold, release, or delete messages.</p>
</div>

<div class="grid-4" style="margin-bottom:1.25rem">
    <div class="stat-card"><div class="stat-value"><?= $qActive + $qDeferred + $qHold ?></div><div class="stat-label">Total</div></div>
    <div class="stat-card" style="border-left:3px solid #22c55e"><div class="stat-value" id="qa"><?= $qActive ?></div><div class="stat-label">Active</div></div>
    <div class="stat-card" style="border-left:3px solid #f59e0b"><div class="stat-value" id="qd"><?= $qDeferred ?></div><div class="stat-label">Deferred</div></div>
    <div class="stat-card" style="border-left:3px solid #ef4444"><div class="stat-value" id="qh"><?= $qHold ?></div><div class="stat-label">Hold</div></div>
</div>

<div class="ec2-action-bar" style="margin-bottom:1rem">
    <div class="ec2-action-left">
        <button class="ec2-btn ec2-btn-primary" onclick="flushQueue()">Flush All</button>
        <button class="ec2-btn ec2-btn-danger" onclick="deleteAll()">Delete All</button>
        <button class="ec2-btn ec2-btn-sm" onclick="loadQueue()">Refresh</button>
    </div>
</div>

<?php if ($qErr): ?>
<div class="card" style="margin-bottom:1rem;border-left:3px solid #ef4444">
    <div style="padding:.75rem;color:var(--red);font-size:.82rem"><strong>Agent error:</strong> <?= h($qErr) ?></div>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-header">
        <span>Queued Messages <span style="font-weight:400;color:var(--text-light);font-size:.8rem" id="q-count">(<?= count($entries) ?>)</span></span>
    </div>
    <div class="ec2-grid-container" id="queue-table">
        <?php if (count($entries) > 0): ?>
        <table class="ec2-grid">
            <thead><tr><th>Queue ID</th><th>Sender</th><th>Recipients</th><th>Size</th><th>Arrival</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($entries as $e):
                $id = $e['queue_id'] ?? '';
                $sender = $e['sender'] ?? '';
                $recipients = $e['recipients'] ?? [];
                if (is_array($recipients)) $recipients = implode(', ', $recipients);
                $size = (int)($e['message_size'] ?? 0);
                $arrival = $e['arrival_time'] ?? '';
                $st = $e['status'] ?? '';
                $cls = stripos($st,'active')!==false?'badge-green':(stripos($st,'deferred')!==false?'badge-yellow':(stripos($st,'hold')!==false?'badge-red':'badge-gray'));
            ?>
            <tr>
                <td><code style="font-size:.72rem"><?= h($id) ?></code></td>
                <td style="font-size:.78rem"><?= h($sender) ?></td>
                <td style="font-size:.78rem;max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= h($recipients) ?></td>
                <td style="font-size:.78rem"><?= h(fmt_bytes($size)) ?></td>
                <td style="font-size:.74rem;color:var(--text-secondary)"><?= h($arrival) ?></td>
                <td><span class="badge <?= $cls ?>"><?= h($st) ?></span></td>
                <td style="white-space:nowrap">
                    <button class="ec2-btn ec2-btn-sm" onclick="releaseMsg('<?= h($id) ?>')">Release</button>
                    <button class="ec2-btn ec2-btn-sm" onclick="holdMsg('<?= h($id) ?>')">Hold</button>
                    <button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="delMsg('<?= h($id) ?>')">Delete</button>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php elseif ($qRaw): ?>
        <pre style="padding:.75rem;font-size:.74rem;background:var(--bg-accent);margin:0;white-space:pre-wrap"><?= h($qRaw) ?></pre>
        <?php else: ?>
        <div class="ec2-empty"><p>Queue is empty.</p></div>
        <?php endif; ?>
    </div>
</div>

<script>
function esc(s){var d=document.createElement('div');d.textContent=s||'';return d.innerHTML;}
function api(action,body){var p='action='+encodeURIComponent(action);if(body)p+='&'+new URLSearchParams(body).toString();return fetch('mail-queue.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},credentials:'same-origin',body:p}).then(function(r){return r.json();}).catch(function(){return {error:'Network error'};});}
function fmtBytes(b){b=parseInt(b||0,10);if(b<1024)return b+' B';if(b<1048576)return (b/1024).toFixed(1)+' KB';return (b/1048576).toFixed(1)+' MB';}

function loadQueue(){
    api('list').then(function(d){
        if(!d){return;}
        if(d.error){if(typeof ssToast==='function')ssToast(d.error,'error');return;}
        var arr=d.entries||[];
        var el=document.getElementById('queue-table');
        document.getElementById('q-count').textContent='('+arr.length+')';
        if(!arr.length){el.innerHTML='<div class="ec2-empty"><p>Queue is empty.</p></div>';return;}
        var h='<table class="ec2-grid"><thead><tr><th>Queue ID</th><th>Sender</th><th>Recipients</th><th>Size</th><th>Arrival</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
        arr.forEach(function(e){
            var rec=e.recipients;if(Array.isArray(rec))rec=rec.join(', ');
            var st=e.status||'',cls=st.indexOf('active')>-1?'badge-green':(st.indexOf('deferred')>-1?'badge-yellow':(st.indexOf('hold')>-1?'badge-red':'badge-gray'));
            h+='<tr><td><code style="font-size:.72rem">'+esc(e.queue_id||'')+'</code></td>';
            h+='<td style="font-size:.78rem">'+esc(e.sender||'')+'</td>';
            h+='<td style="font-size:.78rem;max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+esc(rec||'')+'</td>';
            h+='<td style="font-size:.78rem">'+esc(fmtBytes(e.message_size))+'</td>';
            h+='<td style="font-size:.74rem;color:var(--text-secondary)">'+esc(e.arrival_time||'')+'</td>';
            h+='<td><span class="badge '+cls+'">'+esc(st)+'</span></td>';
            h+='<td style="white-space:nowrap">';
            h+='<button class="ec2-btn ec2-btn-sm" onclick="releaseMsg(\''+esc(e.queue_id)+'\')">Release</button> ';
            h+='<button class="ec2-btn ec2-btn-sm" onclick="holdMsg(\''+esc(e.queue_id)+'\')">Hold</button> ';
            h+='<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="delMsg(\''+esc(e.queue_id)+'\')">Delete</button></td></tr>';
        });
        el.innerHTML=h+'</tbody></table>';
    });
}

function flushQueue(){
    if(!confirm('Flush queue? Postfix will retry delivery on all queued messages immediately.'))return;
    api('flush').then(function(d){
        if(d && !d.error){if(typeof ssToast==='function')ssToast('Flushed','success');loadQueue();}
        else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');
    });
}
function deleteAll(){
    if(!confirm('DELETE ALL messages from the queue? This cannot be undone.'))return;
    api('delete_all').then(function(d){
        if(d && !d.error){if(typeof ssToast==='function')ssToast('Deleted','success');loadQueue();}
        else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');
    });
}
function delMsg(id){if(!confirm('Delete '+id+'?'))return;api('delete',{id:id}).then(function(d){if(d&&!d.error){loadQueue();}else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');});}
function holdMsg(id){api('hold',{id:id}).then(function(d){if(d&&!d.error){if(typeof ssToast==='function')ssToast('Held','success');loadQueue();}else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');});}
function releaseMsg(id){api('release',{id:id}).then(function(d){if(d&&!d.error){if(typeof ssToast==='function')ssToast('Released','success');loadQueue();}else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');});}
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

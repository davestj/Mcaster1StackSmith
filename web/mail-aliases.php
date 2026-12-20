<?php
$page_id = 'mail-aliases'; $page_title = 'MC1 Mail — Aliases';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/mail-agent.php';
    mailRequireAuthAjax();
    header('Content-Type: application/json');
    $a = $_POST['action'];
    switch ($a) {
        case 'list':
            echo json_encode(mailAgent('/mail/aliases') ?: ['error' => 'Agent unreachable or /mail/aliases not implemented']);
            break;
        case 'add':
            $src = trim($_POST['source'] ?? '');
            $dst = trim($_POST['destination'] ?? '');
            if (!$src || !$dst) { echo json_encode(['error' => 'source + destination required']); break; }
            echo json_encode(mailAgent('/mail/aliases', 'POST', ['source' => $src, 'destination' => $dst]) ?: ['error' => 'Agent unreachable']);
            break;
        case 'delete':
            $src = trim($_POST['source'] ?? '');
            if (!$src) { echo json_encode(['error' => 'source required']); break; }
            $qs = 'source=' . urlencode($src);
            if (!empty($_POST['destination'])) $qs .= '&destination=' . urlencode($_POST['destination']);
            echo json_encode(mailAgent('/mail/aliases?' . $qs, 'DELETE') ?: ['error' => 'Agent unreachable']);
            break;
        default:
            echo json_encode(['error' => 'Unknown action']);
    }
    exit;
}

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/mail-agent.php';

$resp    = mailAgent('/mail/aliases');
$aliases = (is_array($resp) && !isset($resp['error'])) ? ($resp['aliases'] ?? $resp) : [];
$err     = is_array($resp) ? ($resp['error'] ?? null) : 'No response from agent';
$domains = mailAgent('/mail/domains') ?: [];
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-comms.php'; ?>
<main class="ec2-main" style="padding:1rem">

<?= mailSubNav('mail-aliases') ?>

<div class="page-header">
    <h1>Aliases &amp; Forwarding</h1>
    <p>Virtual aliases (Postfix <code>virtual_alias_maps</code>) — forward mail to other addresses.</p>
</div>

<?php if ($err): ?>
<div class="card" style="margin-bottom:1rem;border-left:3px solid #ef4444">
    <div style="padding:.75rem;color:var(--red);font-size:.82rem"><strong>Agent error:</strong> <?= h($err) ?></div>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:1.25rem">
    <div class="card-header"><span>Add Alias</span></div>
    <div style="padding:.75rem">
        <form onsubmit="event.preventDefault();addAlias()" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
            <div style="flex:1;min-width:220px">
                <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem;color:var(--text-secondary)">Source (alias)</label>
                <input type="email" id="al-src" class="ec2-input" placeholder="alias@bthlcorp.local" required>
            </div>
            <div style="flex:0 0 auto;align-self:center;font-size:1.1rem;color:var(--text-secondary)">&rarr;</div>
            <div style="flex:1;min-width:220px">
                <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem;color:var(--text-secondary)">Destination</label>
                <input type="email" id="al-dst" class="ec2-input" placeholder="user@bthlcorp.local" required>
            </div>
            <button type="submit" class="ec2-btn ec2-btn-primary">Add</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <span>Aliases <span style="font-weight:400;color:var(--text-light);font-size:.8rem" id="a-count">(<?= count($aliases) ?>)</span></span>
        <button class="ec2-btn ec2-btn-sm" onclick="loadAliases()">Refresh</button>
    </div>
    <div class="ec2-grid-container" id="aliases-table">
        <?php if (count($aliases) > 0): ?>
        <table class="ec2-grid">
            <thead><tr><th>Source</th><th></th><th>Destination</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($aliases as $a):
                $src = is_array($a) ? ($a['source'] ?? '') : (string)$a;
                $dst = is_array($a) ? ($a['destination'] ?? '') : '';
            ?>
            <tr>
                <td><code><?= h($src) ?></code></td>
                <td style="text-align:center;color:var(--text-secondary)">&rarr;</td>
                <td><code><?= h($dst) ?></code></td>
                <td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="delAlias('<?= h($src) ?>','<?= h($dst) ?>')">Delete</button></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <div class="ec2-empty"><p>No aliases configured.</p></div>
        <?php endif; ?>
    </div>
</div>

<script>
function esc(s){var d=document.createElement('div');d.textContent=s||'';return d.innerHTML;}
function api(action,body){var p='action='+encodeURIComponent(action);if(body)p+='&'+new URLSearchParams(body).toString();return fetch('mail-aliases.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},credentials:'same-origin',body:p}).then(function(r){return r.json();}).catch(function(){return {error:'Network error'};});}

function loadAliases(){
    api('list').then(function(d){
        if(!d){return;}
        var arr;
        if(d.error){if(typeof ssToast==='function')ssToast(d.error,'error');arr=[];}
        else arr=Array.isArray(d)?d:(d.aliases||[]);
        var el=document.getElementById('aliases-table');
        document.getElementById('a-count').textContent='('+arr.length+')';
        if(!arr.length){el.innerHTML='<div class="ec2-empty"><p>No aliases configured.</p></div>';return;}
        var h='<table class="ec2-grid"><thead><tr><th>Source</th><th></th><th>Destination</th><th>Actions</th></tr></thead><tbody>';
        arr.forEach(function(a){
            var src=typeof a==='object'?(a.source||''):a,dst=typeof a==='object'?(a.destination||''):'';
            h+='<tr><td><code>'+esc(src)+'</code></td><td style="text-align:center;color:var(--text-secondary)">&rarr;</td><td><code>'+esc(dst)+'</code></td>';
            h+='<td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="delAlias(\''+esc(src)+'\',\''+esc(dst)+'\')">Delete</button></td></tr>';
        });
        el.innerHTML=h+'</tbody></table>';
    });
}

function addAlias(){
    var src=document.getElementById('al-src').value.trim(),dst=document.getElementById('al-dst').value.trim();
    if(!src||!dst)return;
    api('add',{source:src,destination:dst}).then(function(d){
        if(d && !d.error){if(typeof ssToast==='function')ssToast('Alias added','success');document.getElementById('al-src').value='';document.getElementById('al-dst').value='';loadAliases();}
        else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');
    });
}

function delAlias(src,dst){
    if(!confirm('Delete alias "'+src+'" → "'+dst+'"?'))return;
    api('delete',{source:src,destination:dst}).then(function(d){
        if(d && !d.error){if(typeof ssToast==='function')ssToast('Deleted','success');loadAliases();}
        else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');
    });
}
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

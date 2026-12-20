<?php
$page_id = 'mail-relay'; $page_title = 'MC1 Mail — Relay & Transport';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/mail-agent.php';
    mailRequireAuthAjax();
    header('Content-Type: application/json');
    $a = $_POST['action'];
    switch ($a) {
        case 'get_relay':
            echo json_encode(mailAgent('/mail/relay') ?: ['error' => 'Agent unreachable or /mail/relay not implemented']);
            break;
        case 'get_transport':
            echo json_encode(mailAgent('/mail/transport') ?: ['error' => 'Agent unreachable or /mail/transport not implemented']);
            break;
        case 'set_mynetworks':
            $v = trim($_POST['value'] ?? '');
            if ($v === '') { echo json_encode(['error' => 'mynetworks value required']); break; }
            echo json_encode(mailAgent('/mail/relay', 'POST', ['key' => 'mynetworks', 'value' => $v]) ?: ['error' => 'Agent unreachable']);
            break;
        case 'set_relay_domains':
            $v = trim($_POST['value'] ?? '');
            echo json_encode(mailAgent('/mail/relay', 'POST', ['key' => 'relay_domains', 'value' => $v]) ?: ['error' => 'Agent unreachable']);
            break;
        case 'add_transport':
            $domain = trim($_POST['domain'] ?? '');
            $rule   = trim($_POST['rule'] ?? '');
            if (!$domain || !$rule) { echo json_encode(['error' => 'domain + rule required']); break; }
            echo json_encode(mailAgent('/mail/transport', 'POST', ['domain' => $domain, 'rule' => $rule]) ?: ['error' => 'Agent unreachable']);
            break;
        case 'remove_transport':
            $domain = trim($_POST['domain'] ?? '');
            if (!$domain) { echo json_encode(['error' => 'domain required']); break; }
            echo json_encode(mailAgent('/mail/transport?domain=' . urlencode($domain), 'DELETE') ?: ['error' => 'Agent unreachable']);
            break;
        default:
            echo json_encode(['error' => 'Unknown action']);
    }
    exit;
}

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/mail-agent.php';

$relay = mailAgent('/mail/relay');
$relayErr = (is_array($relay) && isset($relay['error'])) ? $relay['error'] : null;
$mynetworks    = is_array($relay) ? ($relay['mynetworks']    ?? '') : '';
$relay_domains = is_array($relay) ? ($relay['relay_domains'] ?? '') : '';
$relayhost     = is_array($relay) ? ($relay['relayhost']     ?? '') : '';
$smtpd_relay   = is_array($relay) ? ($relay['smtpd_relay_restrictions'] ?? '') : '';

$transport = mailAgent('/mail/transport');
$transportErr = (is_array($transport) && isset($transport['error'])) ? $transport['error'] : null;
$tEntries = is_array($transport) ? ($transport['entries'] ?? (isset($transport['error']) ? [] : $transport)) : [];
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-comms.php'; ?>
<main class="ec2-main" style="padding:1rem">

<?= mailSubNav('mail-relay') ?>

<div class="page-header">
    <h1>Relay &amp; Transport</h1>
    <p>Postfix <code>mynetworks</code> (relay-from), <code>relay_domains</code> + <code>transport</code> (relay-to / smarthost / per-domain routing).</p>
</div>

<?php if ($relayErr): ?>
<div class="card" style="margin-bottom:1rem;border-left:3px solid #ef4444">
    <div style="padding:.75rem;color:var(--red);font-size:.82rem"><strong>Relay agent error:</strong> <?= h($relayErr) ?></div>
</div>
<?php endif; ?>

<div class="grid-2" style="gap:1rem;margin-bottom:1.25rem">

<div class="card">
    <div class="card-header"><span>mynetworks <span style="color:var(--text-light);font-weight:400;font-size:.78rem">(who can relay through us)</span></span></div>
    <div style="padding:.75rem">
        <p style="font-size:.78rem;color:var(--text-secondary);margin-top:0">CIDR list — every host in these ranges can relay outbound mail through Postfix without auth. Should cover all .local subnets.</p>
        <textarea id="mynetworks" class="ec2-input" rows="2" style="font-family:var(--mono);font-size:.82rem"><?= h($mynetworks) ?></textarea>
        <div style="margin-top:.5rem;display:flex;gap:.4rem;align-items:center">
            <button class="ec2-btn ec2-btn-primary ec2-btn-sm" onclick="saveMyNet()">Save mynetworks</button>
            <span id="mn-msg" style="font-size:.76rem;color:var(--text-light)"></span>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header"><span>relay_domains <span style="color:var(--text-light);font-weight:400;font-size:.78rem">(domains we relay TO)</span></span></div>
    <div style="padding:.75rem">
        <p style="font-size:.78rem;color:var(--text-secondary);margin-top:0">Domains for which Postfix relays to (forwards onward). Empty = relay only for our own destinations.</p>
        <input id="relay_domains" class="ec2-input" value="<?= h($relay_domains) ?>" placeholder="(empty)">
        <div style="margin-top:.5rem;display:flex;gap:.4rem;align-items:center">
            <button class="ec2-btn ec2-btn-primary ec2-btn-sm" onclick="saveRelayDomains()">Save relay_domains</button>
            <span id="rd-msg" style="font-size:.76rem;color:var(--text-light)"></span>
        </div>
    </div>
</div>

</div>

<div class="card" style="margin-bottom:1.25rem">
    <div class="card-header"><span>Read-only context</span></div>
    <table class="data-table">
        <tr><td style="width:220px;font-weight:600;font-size:.82rem;color:var(--text-secondary)">relayhost</td><td style="font-family:var(--mono);font-size:.82rem"><?= h($relayhost ?: '(none)') ?></td></tr>
        <tr><td style="font-weight:600;font-size:.82rem;color:var(--text-secondary)">smtpd_relay_restrictions</td><td style="font-family:var(--mono);font-size:.78rem"><?= h($smtpd_relay ?: '(default)') ?></td></tr>
    </table>
</div>

<div class="card">
    <div class="card-header">
        <span>Transport map <span style="font-weight:400;color:var(--text-light);font-size:.78rem">(<code>/etc/postfix/transport</code>)</span></span>
        <button class="ec2-btn ec2-btn-sm" onclick="loadTransport()">Refresh</button>
    </div>
    <?php if ($transportErr): ?>
    <div style="padding:.75rem;color:var(--red);font-size:.82rem;border-bottom:1px solid var(--border-light)"><strong>Transport agent error:</strong> <?= h($transportErr) ?></div>
    <?php endif; ?>
    <div style="padding:.75rem;border-bottom:1px solid var(--border-light)">
        <form onsubmit="event.preventDefault();addTransport()" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
            <div style="flex:1;min-width:180px">
                <label style="display:block;font-size:.76rem;font-weight:600;color:var(--text-secondary);margin-bottom:.2rem">Domain</label>
                <input type="text" id="t-domain" class="ec2-input" placeholder="example.com" required>
            </div>
            <div style="flex:2;min-width:280px">
                <label style="display:block;font-size:.76rem;font-weight:600;color:var(--text-secondary);margin-bottom:.2rem">Rule</label>
                <input type="text" id="t-rule" class="ec2-input" placeholder="smtp:[mail.example.com]:25  or  local:" required>
            </div>
            <button type="submit" class="ec2-btn ec2-btn-primary">Add</button>
        </form>
    </div>
    <div class="ec2-grid-container" id="transport-table">
        <?php if (count($tEntries) > 0): ?>
        <table class="ec2-grid">
            <thead><tr><th>Domain</th><th>Rule</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($tEntries as $te):
                $td = is_array($te) ? ($te['domain'] ?? '') : '';
                $tr = is_array($te) ? ($te['rule'] ?? '') : '';
            ?>
            <tr>
                <td style="font-weight:600"><?= h($td) ?></td>
                <td><code style="font-size:.78rem"><?= h($tr) ?></code></td>
                <td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="delTransport('<?= h($td) ?>')">Delete</button></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <div class="ec2-empty"><p>No transport map entries.</p></div>
        <?php endif; ?>
    </div>
</div>

<script>
function esc(s){var d=document.createElement('div');d.textContent=s||'';return d.innerHTML;}
function api(action,body){var p='action='+encodeURIComponent(action);if(body)p+='&'+new URLSearchParams(body).toString();return fetch('mail-relay.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},credentials:'same-origin',body:p}).then(function(r){return r.json();}).catch(function(){return {error:'Network error'};});}

function saveMyNet(){
    var v=document.getElementById('mynetworks').value.trim(),m=document.getElementById('mn-msg');
    if(!v){m.textContent='value required';m.style.color='var(--red)';return;}
    m.textContent='Saving…';m.style.color='var(--text-light)';
    api('set_mynetworks',{value:v}).then(function(d){
        if(d && !d.error){m.textContent='Saved. Reload Postfix to apply.';m.style.color='#16a34a';}
        else{m.textContent=d?.error||'Failed';m.style.color='var(--red)';}
    });
}

function saveRelayDomains(){
    var v=document.getElementById('relay_domains').value.trim(),m=document.getElementById('rd-msg');
    m.textContent='Saving…';m.style.color='var(--text-light)';
    api('set_relay_domains',{value:v}).then(function(d){
        if(d && !d.error){m.textContent='Saved. Reload Postfix to apply.';m.style.color='#16a34a';}
        else{m.textContent=d?.error||'Failed';m.style.color='var(--red)';}
    });
}

function loadTransport(){
    api('get_transport').then(function(d){
        var el=document.getElementById('transport-table');
        if(!d){return;}
        if(d.error){el.innerHTML='<div class="ec2-empty"><p>'+esc(d.error)+'</p></div>';return;}
        var arr=Array.isArray(d)?d:(d.entries||[]);
        if(!arr.length){el.innerHTML='<div class="ec2-empty"><p>No transport map entries.</p></div>';return;}
        var h='<table class="ec2-grid"><thead><tr><th>Domain</th><th>Rule</th><th>Actions</th></tr></thead><tbody>';
        arr.forEach(function(t){
            h+='<tr><td style="font-weight:600">'+esc(t.domain)+'</td><td><code style="font-size:.78rem">'+esc(t.rule)+'</code></td>';
            h+='<td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="delTransport(\''+esc(t.domain)+'\')">Delete</button></td></tr>';
        });
        el.innerHTML=h+'</tbody></table>';
    });
}

function addTransport(){
    var d=document.getElementById('t-domain').value.trim(),r=document.getElementById('t-rule').value.trim();
    if(!d||!r)return;
    api('add_transport',{domain:d,rule:r}).then(function(x){
        if(x && !x.error){if(typeof ssToast==='function')ssToast('Added','success');document.getElementById('t-domain').value='';document.getElementById('t-rule').value='';loadTransport();}
        else if(typeof ssToast==='function')ssToast(x?.error||'Failed','error');
    });
}

function delTransport(d){
    if(!confirm('Delete transport rule for "'+d+'"?'))return;
    api('remove_transport',{domain:d}).then(function(x){
        if(x && !x.error){if(typeof ssToast==='function')ssToast('Removed','success');loadTransport();}
        else if(typeof ssToast==='function')ssToast(x?.error||'Failed','error');
    });
}
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

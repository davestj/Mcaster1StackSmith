<?php
$page_id = 'mail-mailboxes'; $page_title = 'MC1 Mail — Mailboxes';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/mail-agent.php';
    mailRequireAuthAjax();
    header('Content-Type: application/json');
    $a = $_POST['action'];
    switch ($a) {
        case 'list':
            echo json_encode(mailAgent('/mail/mailboxes') ?: ['error' => 'Agent unreachable']);
            break;
        case 'create':
            $email = trim($_POST['email'] ?? '');
            $pass  = (string)($_POST['password'] ?? '');
            if (!$email || !$pass) { echo json_encode(['error' => 'Email + password required']); break; }
            $atIdx = strpos($email, '@');
            if ($atIdx === false) { echo json_encode(['error' => 'Invalid email']); break; }
            $domain = substr($email, $atIdx + 1);
            echo json_encode(mailAgent('/mail/mailboxes', 'POST', ['email' => $email, 'password' => $pass, 'domain' => $domain]) ?: ['error' => 'Agent unreachable']);
            break;
        case 'delete':
            $email = trim($_POST['email'] ?? '');
            if (!$email) { echo json_encode(['error' => 'Email required']); break; }
            echo json_encode(mailAgent('/mail/mailboxes?email=' . urlencode($email), 'DELETE') ?: ['error' => 'Agent unreachable']);
            break;
        case 'reset_password':
            $email = trim($_POST['email'] ?? '');
            $pass  = (string)($_POST['password'] ?? '');
            if (!$email || !$pass) { echo json_encode(['error' => 'Email + password required']); break; }
            echo json_encode(mailAgent('/mail/mailboxes/password', 'POST', ['email' => $email, 'password' => $pass]) ?: ['error' => 'Agent unreachable or endpoint not implemented']);
            break;
        default:
            echo json_encode(['error' => 'Unknown action']);
    }
    exit;
}

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/mail-agent.php';

$mailboxes = mailAgent('/mail/mailboxes') ?: [];
$domains   = mailAgent('/mail/domains') ?: [];
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-comms.php'; ?>
<main class="ec2-main" style="padding:1rem">

<?= mailSubNav('mail-mailboxes') ?>

<div class="page-header">
    <h1>Virtual Mailboxes</h1>
    <p>Per-user mailboxes across all configured .local domains.</p>
</div>

<div class="card" style="margin-bottom:1.25rem">
    <div class="card-header">
        <span>Mailboxes <span style="font-weight:400;color:var(--text-light);font-size:.8rem" id="mb-count">(<?= count($mailboxes) ?>)</span></span>
        <div style="display:flex;gap:.35rem">
            <input type="text" id="mb-filter" class="ec2-input" placeholder="Filter…" oninput="renderMb()" style="width:200px;font-size:.82rem">
            <button class="ec2-btn ec2-btn-sm" onclick="loadMb()">Refresh</button>
            <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="openCreate()">Create Mailbox</button>
        </div>
    </div>
    <div class="ec2-grid-container">
        <table class="ec2-grid" id="mb-table">
            <thead><tr><th>Email</th><th>Domain</th><th>User</th><th>Status</th><th style="width:200px">Actions</th></tr></thead>
            <tbody id="mb-tbody"></tbody>
        </table>
    </div>
</div>

<!-- Create Mailbox -->
<div id="modal-create" class="ss-modal" style="display:none" onclick="if(event.target===this)closeModal('modal-create')">
    <div class="ss-modal-content" style="max-width:480px">
        <div class="ss-modal-header"><h2>Create Mailbox</h2><button class="ss-modal-close" onclick="closeModal('modal-create')">&times;</button></div>
        <form onsubmit="event.preventDefault();submitCreate()">
            <div class="ec2-form-row"><label>Username <span style="color:var(--red)">*</span></label><input type="text" class="ec2-input" id="cm-user" placeholder="alice"></div>
            <div class="ec2-form-row"><label>Domain <span style="color:var(--red)">*</span></label>
                <select class="ec2-input" id="cm-domain">
                <?php foreach ($domains as $d): $n = $d['domain'] ?? ($d['name'] ?? ''); if (!$n) continue; ?>
                    <option value="<?= h($n) ?>"><?= h($n) ?></option>
                <?php endforeach; ?>
                </select>
            </div>
            <div class="ec2-form-row"><label>Password <span style="color:var(--red)">*</span></label><input type="password" class="ec2-input" id="cm-pass" minlength="8" placeholder="≥8 chars"></div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Create</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-create')">Cancel</button>
                <span id="cm-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </form>
    </div>
</div>

<!-- Reset Password -->
<div id="modal-reset" class="ss-modal" style="display:none" onclick="if(event.target===this)closeModal('modal-reset')">
    <div class="ss-modal-content" style="max-width:480px">
        <div class="ss-modal-header"><h2>Reset Password</h2><button class="ss-modal-close" onclick="closeModal('modal-reset')">&times;</button></div>
        <form onsubmit="event.preventDefault();submitReset()">
            <div class="ec2-form-row"><label>Mailbox</label><input type="text" class="ec2-input" id="rp-email" readonly style="background:var(--bg-accent)"></div>
            <div class="ec2-form-row"><label>New Password</label><input type="password" class="ec2-input" id="rp-pass" minlength="8" required></div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Reset</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-reset')">Cancel</button>
                <span id="rp-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </form>
    </div>
</div>

<script>
var allMb = <?= json_encode($mailboxes) ?>;
function esc(s){var d=document.createElement('div');d.textContent=s||'';return d.innerHTML;}
function api(action,body){var p='action='+encodeURIComponent(action);if(body)p+='&'+new URLSearchParams(body).toString();return fetch('mail-mailboxes.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},credentials:'same-origin',body:p}).then(function(r){return r.json();}).catch(function(){return {error:'Network error'};});}
function openModal(id){document.getElementById(id).style.display='flex';}
function closeModal(id){document.getElementById(id).style.display='none';}

function renderMb(){
    var q=(document.getElementById('mb-filter').value||'').toLowerCase();
    var rows=allMb.filter(function(m){if(!q)return true;return ((m.email||'')+(m.domain||'')+(m.user||'')).toLowerCase().indexOf(q)>-1;});
    var t=document.getElementById('mb-tbody');
    document.getElementById('mb-count').textContent='('+rows.length+'/'+allMb.length+')';
    if(!rows.length){t.innerHTML='<tr><td colspan="5" class="ec2-empty">No mailboxes.</td></tr>';return;}
    var h='';
    rows.forEach(function(m){
        var st=m.status||'active',cls=st==='active'?'badge-green':'badge-red';
        h+='<tr><td style="font-weight:600">'+esc(m.email)+'</td><td><code style="font-size:.74rem">'+esc(m.domain)+'</code></td><td>'+esc(m.user||'')+'</td>';
        h+='<td><span class="badge '+cls+'">'+esc(st)+'</span></td>';
        h+='<td style="white-space:nowrap"><button class="ec2-btn ec2-btn-sm" onclick="openReset(\''+esc(m.email)+'\')">Reset</button> ';
        h+='<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="delMb(\''+esc(m.email)+'\')">Delete</button></td></tr>';
    });
    t.innerHTML=h;
}

function loadMb(){
    api('list').then(function(d){
        if(!d){return;}
        if(d.error){if(typeof ssToast==='function')ssToast(d.error,'error');return;}
        allMb=Array.isArray(d)?d:(d.mailboxes||[]);
        renderMb();
    });
}

function openCreate(){document.getElementById('cm-user').value='';document.getElementById('cm-pass').value='';document.getElementById('cm-msg').textContent='';openModal('modal-create');}
function submitCreate(){
    var u=document.getElementById('cm-user').value.trim(),dom=document.getElementById('cm-domain').value,pw=document.getElementById('cm-pass').value;
    var m=document.getElementById('cm-msg');
    if(!u||!pw){m.textContent='Username + password required';m.style.color='var(--red)';return;}
    var email=u+'@'+dom;
    m.textContent='Creating…';m.style.color='var(--text-light)';
    api('create',{email:email,password:pw}).then(function(d){
        if(d && !d.error){m.textContent='Created.';m.style.color='#16a34a';closeModal('modal-create');loadMb();}
        else{m.textContent=d?.error||'Failed';m.style.color='var(--red)';}
    });
}

function delMb(email){
    if(!confirm('Delete mailbox '+email+'? Maildir will be archived to .archived-…'))return;
    api('delete',{email:email}).then(function(d){
        if(d && !d.error){if(typeof ssToast==='function')ssToast('Deleted','success');loadMb();}
        else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');
    });
}

function openReset(email){document.getElementById('rp-email').value=email;document.getElementById('rp-pass').value='';document.getElementById('rp-msg').textContent='';openModal('modal-reset');}
function submitReset(){
    var email=document.getElementById('rp-email').value,pw=document.getElementById('rp-pass').value;
    var m=document.getElementById('rp-msg');
    if(!pw){m.textContent='Password required';m.style.color='var(--red)';return;}
    api('reset_password',{email:email,password:pw}).then(function(d){
        if(d && !d.error){m.textContent='Reset.';m.style.color='#16a34a';setTimeout(function(){closeModal('modal-reset');},800);}
        else{m.textContent=d?.error||'Failed';m.style.color='var(--red)';}
    });
}

renderMb();
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

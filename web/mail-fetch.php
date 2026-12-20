<?php
$page_id = 'mail-fetch'; $page_title = 'MC1 Mail — Fetch / IMAP Sync';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/mail-agent.php';
    mailRequireAuthAjax();
    header('Content-Type: application/json');
    $a = $_POST['action'];

    switch ($a) {
        case 'list':
            echo json_encode(mailAgent('/mail/fetch') ?: ['error' => 'Agent unreachable or /mail/fetch not implemented']);
            break;

        case 'add':
            $body = [
                'name'           => trim($_POST['name'] ?? ''),
                'imap_host'      => trim($_POST['imap_host'] ?? ''),
                'imap_port'      => (int)($_POST['imap_port'] ?? 993),
                'imap_ssl'       => !empty($_POST['imap_ssl']),
                'username'       => trim($_POST['username'] ?? ''),
                'password'       => (string)($_POST['password'] ?? ''),
                'local_mailbox'  => trim($_POST['local_mailbox'] ?? ''),
                'subfolder'      => trim($_POST['subfolder'] ?? ''),
                'patterns'       => trim($_POST['patterns'] ?? '*'),
                'schedule_min'   => (int)($_POST['schedule_min'] ?? 0),
            ];
            foreach (['name','imap_host','username','password','local_mailbox'] as $k) {
                if ($body[$k] === '') { echo json_encode(['error' => "$k required"]); exit; }
            }
            echo json_encode(mailAgent('/mail/fetch', 'POST', $body) ?: ['error' => 'Agent unreachable']);
            break;

        case 'edit':
            $body = [
                'id'             => trim($_POST['id'] ?? ''),
                'name'           => trim($_POST['name'] ?? ''),
                'imap_host'      => trim($_POST['imap_host'] ?? ''),
                'imap_port'      => (int)($_POST['imap_port'] ?? 993),
                'imap_ssl'       => !empty($_POST['imap_ssl']),
                'username'       => trim($_POST['username'] ?? ''),
                'local_mailbox'  => trim($_POST['local_mailbox'] ?? ''),
                'subfolder'      => trim($_POST['subfolder'] ?? ''),
                'patterns'       => trim($_POST['patterns'] ?? '*'),
                'schedule_min'   => (int)($_POST['schedule_min'] ?? 0),
            ];
            // Password optional on edit — only sent if non-empty.
            $pw = (string)($_POST['password'] ?? '');
            if ($pw !== '') $body['password'] = $pw;
            if ($body['id'] === '') { echo json_encode(['error' => 'id required']); exit; }
            echo json_encode(mailAgent('/mail/fetch/edit', 'POST', $body) ?: ['error' => 'Agent unreachable']);
            break;

        case 'delete':
            $id = trim($_POST['id'] ?? '');
            if (!$id) { echo json_encode(['error' => 'id required']); exit; }
            echo json_encode(mailAgent('/mail/fetch?id=' . urlencode($id), 'DELETE') ?: ['error' => 'Agent unreachable']);
            break;

        case 'run':
            $id = trim($_POST['id'] ?? '');
            if (!$id) { echo json_encode(['error' => 'id required']); exit; }
            echo json_encode(mailAgent('/mail/fetch/run', 'POST', ['id' => $id]) ?: ['error' => 'Agent unreachable']);
            break;

        case 'log':
            $id = trim($_POST['id'] ?? '');
            if (!$id) { echo json_encode(['error' => 'id required']); exit; }
            echo json_encode(mailAgent('/mail/fetch/log?id=' . urlencode($id)) ?: ['error' => 'Agent unreachable']);
            break;

        default:
            echo json_encode(['error' => 'Unknown action']);
    }
    exit;
}

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/mail-agent.php';

$resp     = mailAgent('/mail/fetch');
$accounts = (is_array($resp) && !isset($resp['error'])) ? ($resp['accounts'] ?? []) : [];
$err      = is_array($resp) ? ($resp['error'] ?? null) : 'No response from agent';
$mbsync   = is_array($resp) ? ($resp['mbsync_installed'] ?? null) : null;

$mailboxes = mailAgent('/mail/mailboxes') ?: [];
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-comms.php'; ?>
<main class="ec2-main" style="padding:1rem">

<?= mailSubNav('mail-fetch') ?>

<div class="page-header">
    <h1>External IMAP Fetch / Sync</h1>
    <p>One-way pull from external accounts (Gmail, Outlook, public-cloud mail, any IMAP) into a local Maildir subfolder via <code>mbsync</code>. Like an alias — no SMTP relay involved.</p>
</div>

<?php if ($err): ?>
<div class="card" style="margin-bottom:1rem;border-left:3px solid #ef4444">
    <div style="padding:.75rem;color:var(--red);font-size:.82rem"><strong>Agent error:</strong> <?= h($err) ?></div>
</div>
<?php endif; ?>

<?php if ($mbsync === false): ?>
<div class="card" style="margin-bottom:1rem;border-left:3px solid #f59e0b">
    <div style="padding:.75rem;color:#92400e;font-size:.82rem"><strong>mbsync not installed</strong> on the mc1-mail agent. Install with: <code>apt-get install -y isync</code></div>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:1.25rem">
    <div class="card-header">
        <span>Configured Accounts <span style="font-weight:400;color:var(--text-light);font-size:.8rem" id="f-count">(<?= count($accounts) ?>)</span></span>
        <div style="display:flex;gap:.35rem">
            <button class="ec2-btn ec2-btn-sm" onclick="loadAccounts()">Refresh</button>
            <button class="ec2-btn ec2-btn-sm" onclick="quickAddCloud()" title="Pre-fill the form for the US-East public cloud mail server">Quick Add: US-East Cloud</button>
            <button class="ec2-btn ec2-btn-sm" onclick="quickAddGmail()" title="Pre-fill the form for Gmail (use a Google App Password)">Quick Add: Gmail</button>
            <button class="ec2-btn ec2-btn-sm" onclick="quickAddOutlook()" title="Pre-fill the form for Outlook / M365">Quick Add: Outlook</button>
            <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="openAccountModal()">Add Account</button>
        </div>
    </div>
    <div class="ec2-grid-container" id="accounts-table">
        <?php if (count($accounts) === 0): ?>
        <div class="ec2-empty"><p>No fetch accounts configured. Click <strong>Add Account</strong> to set up your first.</p></div>
        <?php else: ?>
        <table class="ec2-grid">
            <thead><tr><th>Name</th><th>Source (IMAP)</th><th>→ Local Mailbox</th><th>Folder</th><th>Last Run</th><th>Status</th><th style="width:230px">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($accounts as $acc):
                $stCls = ($acc['last_status'] ?? '') === 'ok' ? 'badge-green' : (($acc['last_status'] ?? '') === 'error' ? 'badge-red' : 'badge-gray');
            ?>
            <tr>
                <td style="font-weight:600"><?= h($acc['name'] ?? '') ?></td>
                <td><code style="font-size:.74rem"><?= h(($acc['username'] ?? '') . '@' . ($acc['imap_host'] ?? '') . ':' . ($acc['imap_port'] ?? '')) ?><?= !empty($acc['imap_ssl']) ? ' (SSL)' : '' ?></code></td>
                <td><code style="font-size:.74rem"><?= h($acc['local_mailbox'] ?? '') ?></code></td>
                <td><code style="font-size:.74rem">.Fetched-<?= h($acc['subfolder'] ?? $acc['name'] ?? '') ?></code></td>
                <td style="font-size:.74rem;color:var(--text-secondary)"><?= h($acc['last_run'] ?? '(never)') ?></td>
                <td><span class="badge <?= $stCls ?>"><?= h($acc['last_status'] ?? '-') ?></span></td>
                <td style="white-space:nowrap">
                    <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="runNow('<?= h($acc['id']) ?>')">Run Now</button>
                    <button class="ec2-btn ec2-btn-sm" onclick="viewLog('<?= h($acc['id']) ?>')">Log</button>
                    <button class="ec2-btn ec2-btn-sm" onclick="openEdit('<?= h($acc['id']) ?>')">Edit</button>
                    <button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="delAcc('<?= h($acc['id']) ?>','<?= h($acc['name'] ?? '') ?>')">Del</button>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- Add / Edit modal -->
<div id="modal-account" class="ss-modal" style="display:none" onclick="if(event.target===this)closeModal('modal-account')">
    <div class="ss-modal-content" style="max-width:640px">
        <div class="ss-modal-header"><h2 id="acc-modal-title">Add Fetch Account</h2><button class="ss-modal-close" onclick="closeModal('modal-account')">&times;</button></div>
        <form onsubmit="event.preventDefault();submitAccount()">
            <input type="hidden" id="acc-id">
            <div class="ec2-form-row"><label>Name <span style="color:var(--red)">*</span></label><input type="text" class="ec2-input" id="acc-name" placeholder="e.g. Personal-Cloud, Work-Gmail" required></div>
            <div style="display:grid;grid-template-columns:2fr 1fr 1fr;gap:.5rem">
                <div class="ec2-form-row"><label>IMAP Host <span style="color:var(--red)">*</span></label><input type="text" class="ec2-input" id="acc-host" placeholder="imap.gmail.com" required></div>
                <div class="ec2-form-row"><label>Port</label><input type="number" class="ec2-input" id="acc-port" value="993" min="1" max="65535"></div>
                <div class="ec2-form-row"><label>SSL</label><label style="display:flex;gap:.4rem;align-items:center;padding-top:.5rem"><input type="checkbox" id="acc-ssl" checked> Enabled</label></div>
            </div>
            <div class="ec2-form-row"><label>Remote Username <span style="color:var(--red)">*</span></label><input type="text" class="ec2-input" id="acc-user" placeholder="user@gmail.com" required></div>
            <div class="ec2-form-row"><label>Remote Password <span style="color:var(--red)" id="acc-pw-req">*</span> <span style="font-size:.72rem;color:var(--text-light)">(stored 0600 root-only on agent host)</span></label><input type="password" class="ec2-input" id="acc-pass" placeholder="App password / OAuth not yet supported"></div>
            <div class="ec2-form-row"><label>Deliver To Local Mailbox <span style="color:var(--red)">*</span></label>
                <select class="ec2-input" id="acc-local" required>
                    <option value="">-- choose --</option>
                <?php foreach ($mailboxes as $mb): ?>
                    <option value="<?= h($mb['email'] ?? '') ?>"><?= h($mb['email'] ?? '') ?></option>
                <?php endforeach; ?>
                </select>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem">
                <div class="ec2-form-row"><label>Subfolder Name</label><input type="text" class="ec2-input" id="acc-subfolder" placeholder="(default: account name)"></div>
                <div class="ec2-form-row"><label>Folder Patterns</label><input type="text" class="ec2-input" id="acc-patterns" value="*" placeholder="*"></div>
            </div>
            <div class="ec2-form-row"><label>Schedule (minutes between runs)</label><input type="number" class="ec2-input" id="acc-sched" value="0" min="0" max="1440"><span style="font-size:.72rem;color:var(--text-light)">0 = manual only</span></div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Save</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-account')">Cancel</button>
                <span id="acc-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </form>
    </div>
</div>

<!-- Log viewer -->
<div id="modal-log" class="ss-modal" style="display:none" onclick="if(event.target===this)closeModal('modal-log')">
    <div class="ss-modal-content" style="max-width:900px;width:96%">
        <div class="ss-modal-header"><h2 id="log-title">Run Log</h2><button class="ss-modal-close" onclick="closeModal('modal-log')">&times;</button></div>
        <pre id="log-body" style="max-height:500px;overflow:auto;padding:.75rem;font-size:.74rem;line-height:1.5;background:#0b1220;color:#cdd9e5;margin:0;white-space:pre-wrap;word-break:break-all">Loading…</pre>
    </div>
</div>

<script>
var allAccounts = <?= json_encode($accounts) ?>;
function esc(s){var d=document.createElement('div');d.textContent=s||'';return d.innerHTML;}
function api(action,body){var p='action='+encodeURIComponent(action);if(body)p+='&'+new URLSearchParams(body).toString();return fetch('mail-fetch.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},credentials:'same-origin',body:p}).then(function(r){return r.json();}).catch(function(){return {error:'Network error'};});}
function openModal(id){document.getElementById(id).style.display='flex';}
function closeModal(id){document.getElementById(id).style.display='none';}

function loadAccounts(){
    api('list').then(function(d){
        if(!d){return;}
        if(d.error){if(typeof ssToast==='function')ssToast(d.error,'error');return;}
        allAccounts=d.accounts||[];
        renderAccounts();
    });
}

function renderAccounts(){
    var el=document.getElementById('accounts-table');
    document.getElementById('f-count').textContent='('+allAccounts.length+')';
    if(!allAccounts.length){el.innerHTML='<div class="ec2-empty"><p>No fetch accounts configured.</p></div>';return;}
    var h='<table class="ec2-grid"><thead><tr><th>Name</th><th>Source (IMAP)</th><th>→ Local Mailbox</th><th>Folder</th><th>Last Run</th><th>Status</th><th style="width:230px">Actions</th></tr></thead><tbody>';
    allAccounts.forEach(function(a){
        var st=a.last_status||'',cls=st==='ok'?'badge-green':(st==='error'?'badge-red':'badge-gray');
        var ssl=a.imap_ssl?' (SSL)':'';
        h+='<tr><td style="font-weight:600">'+esc(a.name)+'</td>';
        h+='<td><code style="font-size:.74rem">'+esc((a.username||'')+'@'+(a.imap_host||'')+':'+(a.imap_port||''))+esc(ssl)+'</code></td>';
        h+='<td><code style="font-size:.74rem">'+esc(a.local_mailbox||'')+'</code></td>';
        h+='<td><code style="font-size:.74rem">.Fetched-'+esc(a.subfolder||a.name||'')+'</code></td>';
        h+='<td style="font-size:.74rem;color:var(--text-secondary)">'+esc(a.last_run||'(never)')+'</td>';
        h+='<td><span class="badge '+cls+'">'+esc(st||'-')+'</span></td>';
        h+='<td style="white-space:nowrap">';
        h+='<button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="runNow(\''+esc(a.id)+'\')">Run Now</button> ';
        h+='<button class="ec2-btn ec2-btn-sm" onclick="viewLog(\''+esc(a.id)+'\')">Log</button> ';
        h+='<button class="ec2-btn ec2-btn-sm" onclick="openEdit(\''+esc(a.id)+'\')">Edit</button> ';
        h+='<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="delAcc(\''+esc(a.id)+'\',\''+esc(a.name)+'\')">Del</button>';
        h+='</td></tr>';
    });
    el.innerHTML=h+'</tbody></table>';
}

function openAccountModal(){
    document.getElementById('acc-modal-title').textContent='Add Fetch Account';
    document.getElementById('acc-id').value='';
    document.getElementById('acc-name').value='';
    document.getElementById('acc-host').value='';
    document.getElementById('acc-port').value=993;
    document.getElementById('acc-ssl').checked=true;
    document.getElementById('acc-user').value='';
    document.getElementById('acc-pass').value='';
    document.getElementById('acc-local').value='';
    document.getElementById('acc-subfolder').value='';
    document.getElementById('acc-patterns').value='*';
    document.getElementById('acc-sched').value=0;
    document.getElementById('acc-msg').textContent='';
    document.getElementById('acc-pw-req').style.display='inline';
    openModal('modal-account');
}

function _prefill(o){
    openAccountModal();
    document.getElementById('acc-name').value = o.name || '';
    document.getElementById('acc-host').value = o.host || '';
    document.getElementById('acc-port').value = o.port || 993;
    document.getElementById('acc-ssl').checked = o.ssl !== false;
    document.getElementById('acc-user').value = o.user || '';
    document.getElementById('acc-subfolder').value = o.subfolder || (o.name||'').replace(/\s+/g,'-');
    document.getElementById('acc-patterns').value = o.patterns || '*';
    document.getElementById('acc-msg').textContent = o.note || '';
    document.getElementById('acc-msg').style.color = 'var(--text-light)';
}

function quickAddCloud(){
    _prefill({
        name: 'US-East-Cloud',
        host: '135.148.27.174',
        port: 993,
        ssl: true,
        user: '',  // user fills their cloud-mail account here
        subfolder: 'US-East-Cloud',
        patterns: '*',
        note: 'Source: public cloud mail (US-East). Enter your cloud-mail username + password.'
    });
}
function quickAddGmail(){
    _prefill({
        name: 'Gmail',
        host: 'imap.gmail.com',
        port: 993,
        ssl: true,
        user: '',
        subfolder: 'Gmail',
        patterns: '"[Gmail]/All Mail" "INBOX"',
        note: 'Use a Google App Password (regular password is rejected). 2-step required.'
    });
}
function quickAddOutlook(){
    _prefill({
        name: 'Outlook',
        host: 'outlook.office365.com',
        port: 993,
        ssl: true,
        user: '',
        subfolder: 'Outlook',
        patterns: 'INBOX',
        note: 'Microsoft now requires OAuth2 for IMAP — basic-auth IMAP must be enabled by tenant admin.'
    });
}

function openEdit(id){
    var a=allAccounts.find(function(x){return x.id===id;});
    if(!a)return;
    document.getElementById('acc-modal-title').textContent='Edit Fetch Account: '+a.name;
    document.getElementById('acc-id').value=a.id;
    document.getElementById('acc-name').value=a.name||'';
    document.getElementById('acc-host').value=a.imap_host||'';
    document.getElementById('acc-port').value=a.imap_port||993;
    document.getElementById('acc-ssl').checked=!!a.imap_ssl;
    document.getElementById('acc-user').value=a.username||'';
    document.getElementById('acc-pass').value='';
    document.getElementById('acc-local').value=a.local_mailbox||'';
    document.getElementById('acc-subfolder').value=a.subfolder||'';
    document.getElementById('acc-patterns').value=a.patterns||'*';
    document.getElementById('acc-sched').value=a.schedule_min||0;
    document.getElementById('acc-msg').textContent='Leave password blank to keep existing.';
    document.getElementById('acc-msg').style.color='var(--text-light)';
    document.getElementById('acc-pw-req').style.display='none';
    openModal('modal-account');
}

function submitAccount(){
    var id=document.getElementById('acc-id').value;
    var b={
        name: document.getElementById('acc-name').value.trim(),
        imap_host: document.getElementById('acc-host').value.trim(),
        imap_port: document.getElementById('acc-port').value,
        imap_ssl: document.getElementById('acc-ssl').checked?1:'',
        username: document.getElementById('acc-user').value.trim(),
        password: document.getElementById('acc-pass').value,
        local_mailbox: document.getElementById('acc-local').value,
        subfolder: document.getElementById('acc-subfolder').value.trim(),
        patterns: document.getElementById('acc-patterns').value.trim()||'*',
        schedule_min: document.getElementById('acc-sched').value
    };
    var m=document.getElementById('acc-msg');
    if(id){b.id=id;}
    m.textContent='Saving…';m.style.color='var(--text-light)';
    api(id?'edit':'add', b).then(function(d){
        if(d && !d.error){m.textContent='Saved.';m.style.color='#16a34a';closeModal('modal-account');loadAccounts();}
        else{m.textContent=d?.error||'Failed';m.style.color='var(--red)';}
    });
}

function delAcc(id,name){
    if(!confirm('Delete fetch account "'+name+'"? Local Maildir contents are NOT touched.'))return;
    api('delete',{id:id}).then(function(d){
        if(d && !d.error){if(typeof ssToast==='function')ssToast('Deleted','success');loadAccounts();}
        else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');
    });
}

function runNow(id){
    if(typeof ssToast==='function')ssToast('Running mbsync…','info');
    api('run',{id:id}).then(function(d){
        if(d && !d.error){
            if(typeof ssToast==='function')ssToast('Run finished — see log','success');
            viewLog(id);
            loadAccounts();
        } else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');
    });
}

function viewLog(id){
    document.getElementById('log-title').textContent='Run Log: '+id;
    document.getElementById('log-body').textContent='Loading…';
    openModal('modal-log');
    api('log',{id:id}).then(function(d){
        var el=document.getElementById('log-body');
        if(!d){el.textContent='(no data)';return;}
        if(d.error){el.textContent='(unavailable: '+d.error+')';return;}
        var t='';
        if(typeof d.log==='string')t=d.log;
        else if(typeof d.output==='string')t=d.output;
        else t=JSON.stringify(d, null, 2);
        el.textContent=t||'(empty)';
        el.scrollTop=el.scrollHeight;
    });
}
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

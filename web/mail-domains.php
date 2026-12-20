<?php
$page_id = 'mail-domains'; $page_title = 'MC1 Mail — Domains';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/mail-agent.php';
    mailRequireAuthAjax();
    header('Content-Type: application/json');
    $a = $_POST['action'];
    switch ($a) {
        case 'list':
            echo json_encode(mailAgent('/mail/domains') ?: ['error' => 'Agent unreachable']);
            break;
        case 'add':
            $domain = trim($_POST['domain'] ?? '');
            if (!$domain) { echo json_encode(['error' => 'Domain required']); break; }
            echo json_encode(mailAgent('/mail/domains', 'POST', ['domain' => $domain]) ?: ['error' => 'Agent unreachable']);
            break;
        case 'remove':
            $domain = trim($_POST['domain'] ?? '');
            if (!$domain) { echo json_encode(['error' => 'Domain required']); break; }
            echo json_encode(mailAgent('/mail/domains?domain=' . urlencode($domain), 'DELETE') ?: ['error' => 'Agent unreachable']);
            break;
        case 'dkim':
            echo json_encode(mailAgent('/mail/dkim') ?: ['error' => 'Agent /mail/dkim not implemented']);
            break;
        case 'dkim_regenerate':
            $domain = trim($_POST['domain'] ?? '');
            if (!$domain) { echo json_encode(['error' => 'Domain required']); break; }
            echo json_encode(mailAgent('/mail/dkim/regenerate', 'POST', ['domain' => $domain]) ?: ['error' => 'Agent unreachable']);
            break;
        default:
            echo json_encode(['error' => 'Unknown action']);
    }
    exit;
}

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/mail-agent.php';

$domains   = mailAgent('/mail/domains') ?: [];
$dkim_data = mailAgent('/mail/dkim');
$dkim_list = (is_array($dkim_data) && !isset($dkim_data['error'])) ? ($dkim_data['domains'] ?? $dkim_data) : [];
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-comms.php'; ?>
<main class="ec2-main" style="padding:1rem">

<?= mailSubNav('mail-domains') ?>

<div class="page-header">
    <h1>Mail Domains</h1>
    <p>Add/remove .local virtual mail domains and manage DKIM keys.</p>
</div>

<div class="card" style="margin-bottom:1.25rem">
    <div class="card-header"><span>Add Mail Domain</span></div>
    <div style="padding:.75rem">
        <form onsubmit="event.preventDefault();addDomain()" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
            <div style="flex:1;min-width:260px">
                <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem;color:var(--text-secondary)">Domain Name</label>
                <input type="text" id="new-domain" class="ec2-input" placeholder="example.local" required>
            </div>
            <button type="submit" class="ec2-btn ec2-btn-primary">Add Domain</button>
        </form>
    </div>
</div>

<div class="card" style="margin-bottom:1.25rem">
    <div class="card-header">
        <span>Configured Domains <span style="font-weight:400;color:var(--text-light);font-size:.8rem" id="d-count">(<?= count($domains) ?>)</span></span>
        <button class="ec2-btn ec2-btn-sm" onclick="loadDomains()">Refresh</button>
    </div>
    <div class="ec2-grid-container" id="domains-table">
        <?php if (count($domains) > 0): ?>
        <table class="ec2-grid">
            <thead><tr><th>Domain</th><th>Mailboxes</th><th>MX Record</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($domains as $d):
                $name = $d['domain'] ?? ($d['name'] ?? '');
                $mb   = $d['mailbox_count'] ?? 0;
                $mx   = $d['mx_record'] ?? '';
            ?>
            <tr>
                <td style="font-weight:600"><?= h($name) ?></td>
                <td><?= (int)$mb ?></td>
                <td><code style="font-size:.74rem"><?= h($mx ?: '(none)') ?></code></td>
                <td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="removeDomain('<?= h($name) ?>')">Remove</button></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <div class="ec2-empty"><p>No domains configured.</p></div>
        <?php endif; ?>
    </div>
</div>

<!-- DKIM / SPF / DMARC -->
<h3 style="font-size:.92rem;font-weight:700;margin:1.25rem 0 .65rem">DKIM / SPF / DMARC</h3>
<div id="dkim-cards">
<?php if (count($domains) === 0): ?>
<div class="card"><div class="ec2-empty"><p>Add a domain first.</p></div></div>
<?php else:
    foreach ($domains as $d):
        $name = $d['domain'] ?? ($d['name'] ?? '');
        $dk = null;
        foreach ($dkim_list as $dd) {
            $dn = is_array($dd) ? ($dd['domain'] ?? '') : '';
            if ($dn === $name) { $dk = $dd; break; }
        }
        $dkim_key  = is_array($dk) ? ($dk['public_key'] ?? $dk['key'] ?? '') : '';
        $dkim_sel  = is_array($dk) ? ($dk['selector'] ?? '') : '';
        $spf_real  = is_array($dk) ? ($dk['spf'] ?? '') : '';
        $dmarc_real = is_array($dk) ? ($dk['dmarc'] ?? '') : '';
?>
<div class="card" style="margin-bottom:1rem">
    <div class="card-header">
        <span style="font-weight:700"><?= h($name) ?></span>
        <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="regenDkim('<?= h($name) ?>')">Regenerate DKIM</button>
    </div>
    <div style="padding:.75rem">
        <div style="margin-bottom:.6rem">
            <div style="font-size:.78rem;font-weight:700;margin-bottom:.3rem;color:var(--text-secondary)">DKIM Public Key<?= $dkim_sel ? ' <span class="badge badge-blue" style="font-size:.65rem">selector: ' . h($dkim_sel) . '</span>' : '' ?></div>
            <pre style="padding:.5rem;background:var(--bg-accent);border-radius:6px;font-size:.7rem;line-height:1.5;white-space:pre-wrap;word-break:break-all;margin:0" id="dkim-key-<?= h($name) ?>"><?= $dkim_key ? h($dkim_key) : '(no DKIM key configured on the agent)' ?></pre>
        </div>
        <div class="grid-2" style="gap:.75rem">
            <div>
                <div style="font-size:.78rem;font-weight:700;margin-bottom:.3rem;color:var(--text-secondary)">SPF Record (live DNS)</div>
                <div style="padding:.5rem;background:var(--bg-accent);border-radius:6px;font-size:.78rem;font-family:var(--mono)" id="spf-<?= h($name) ?>"><?= $spf_real ? h($spf_real) : '(no SPF TXT record found in DNS)' ?></div>
            </div>
            <div>
                <div style="font-size:.78rem;font-weight:700;margin-bottom:.3rem;color:var(--text-secondary)">DMARC Record (live DNS)</div>
                <div style="padding:.5rem;background:var(--bg-accent);border-radius:6px;font-size:.78rem;font-family:var(--mono)" id="dmarc-<?= h($name) ?>"><?= $dmarc_real ? h($dmarc_real) : '(no DMARC TXT record found in DNS)' ?></div>
            </div>
        </div>
    </div>
</div>
<?php endforeach; endif; ?>
</div>

<script>
function esc(s){var d=document.createElement('div');d.textContent=s||'';return d.innerHTML;}
function api(action,body){var p='action='+encodeURIComponent(action);if(body)p+='&'+new URLSearchParams(body).toString();return fetch('mail-domains.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},credentials:'same-origin',body:p}).then(function(r){return r.json();}).catch(function(){return {error:'Network error'};});}

function loadDomains(){
    api('list').then(function(d){
        if(!d || d.error){if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');return;}
        var arr=Array.isArray(d)?d:(d.domains||[]);
        var el=document.getElementById('domains-table');
        document.getElementById('d-count').textContent='('+arr.length+')';
        if(!arr.length){el.innerHTML='<div class="ec2-empty"><p>No domains configured.</p></div>';return;}
        var h='<table class="ec2-grid"><thead><tr><th>Domain</th><th>Mailboxes</th><th>MX Record</th><th>Actions</th></tr></thead><tbody>';
        arr.forEach(function(d){
            var n=d.domain||d.name||'',mb=d.mailbox_count||0,mx=d.mx_record||'';
            h+='<tr><td style="font-weight:600">'+esc(n)+'</td><td>'+esc(mb)+'</td><td><code style="font-size:.74rem">'+esc(mx||'(none)')+'</code></td>';
            h+='<td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="removeDomain(\''+esc(n)+'\')">Remove</button></td></tr>';
        });
        el.innerHTML=h+'</tbody></table>';
    });
}

function addDomain(){
    var n=document.getElementById('new-domain').value.trim();
    if(!n)return;
    if(typeof ssToast==='function')ssToast('Adding '+n+'...','info');
    api('add',{domain:n}).then(function(d){
        if(d && !d.error){if(typeof ssToast==='function')ssToast('Added: '+n,'success');document.getElementById('new-domain').value='';loadDomains();}
        else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');
    });
}

function removeDomain(n){
    if(!confirm('Remove domain "'+n+'"? Mailboxes for this domain will be orphaned.'))return;
    api('remove',{domain:n}).then(function(d){
        if(d && !d.error){if(typeof ssToast==='function')ssToast('Removed: '+n,'success');loadDomains();}
        else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');
    });
}

function regenDkim(n){
    if(!confirm('Regenerate DKIM for "'+n+'"?\n\nWARNING: This INVALIDATES the existing key. You MUST update DNS TXT for "mail._domainkey.'+n+'" with the new public key, or all signed mail from this domain will be rejected by DMARC. Verify DNS first per the never-regenerate-dkim policy.'))return;
    if(typeof ssToast==='function')ssToast('Regenerating DKIM for '+n+'...','info');
    api('dkim_regenerate',{domain:n}).then(function(d){
        if(d && !d.error){
            if(typeof ssToast==='function')ssToast('DKIM regenerated. UPDATE DNS NOW.','success');
            var el=document.getElementById('dkim-key-'+n);
            if(el && (d.public_key||d.key))el.textContent=d.public_key||d.key;
        } else if(typeof ssToast==='function')ssToast(d?.error||'Failed','error');
    });
}
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

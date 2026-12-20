<?php
/**
 * BIND9 Access Control Lists — Webmin parity page.
 *
 * Built-in ACLs (any/none/localhost/localnets) are read-only. Custom ACLs
 * parsed out of named.conf.options ("acl <name> { ... };") are full CRUD.
 *
 * Phase 1 scaffold. Save remains disabled until the named.conf.options
 * stanza editor lands in Phase 6.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND ACLs';

require_once __DIR__ . '/app/inc/bind-shared.php';

/**
 * Validate an ACL match-list entry: an IP, IP/cidr, ACL reference, or "!"
 * negation prefix on any of the above. Names are letters/digits/dash only.
 */
function bind_acls_validate_entry(string $e): ?string {
    $e = trim($e);
    if ($e === '' || strlen($e) > 128) return null;
    if (preg_match('/[\x00-\x1f;|`$<>\'"]/', $e)) return null;
    // Allow leading "!" negation.
    $body = ltrim($e, '!');
    $body = trim($body);
    if ($body === '') return null;
    // Reserved keywords.
    if (in_array($body, ['any', 'none', 'localhost', 'localnets'], true)) return $e;
    // IPv4 / IPv6 with optional /CIDR.
    if (preg_match('#^[0-9a-fA-F:.]+(/\d{1,3})?$#', $body)) return $e;
    // Named ACL reference.
    if (preg_match('/^[A-Za-z0-9_\-]+$/', $body)) return $e;
    return null;
}

bind_handle_ajax([
    'load' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/acls/list');
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];

        $custom = [];
        foreach (($resp['acls'] ?? []) as $a) {
            $custom[] = [
                'name'  => (string)($a['name'] ?? ''),
                'match' => array_values($a['match'] ?? []),
            ];
        }
        return [
            'ok'     => true,
            'config' => [
                'builtin' => [
                    ['name' => 'any',       'desc' => 'Matches any source address'],
                    ['name' => 'none',      'desc' => 'Matches no source address'],
                    ['name' => 'localhost', 'desc' => 'Loopback addresses on this host'],
                    ['name' => 'localnets', 'desc' => 'Networks attached to this host'],
                ],
                'custom' => $custom,
            ],
        ];
    },
    'create_acl' => function (array $p, array $u): array {
        $name = trim((string)($p['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) return ['ok' => false, 'error' => 'invalid ACL name'];
        if (in_array(strtolower($name), ['any','none','localhost','localnets'], true)) {
            return ['ok' => false, 'error' => 'cannot redefine built-in ACL'];
        }
        $rawMatch = $p['match'] ?? [];
        if (is_string($rawMatch)) {
            $rawMatch = preg_split('/[\r\n,]+/', $rawMatch) ?: [];
        }
        $match = [];
        foreach ((array)$rawMatch as $m) {
            $v = bind_acls_validate_entry((string)$m);
            if ($v === null) return ['ok' => false, 'error' => 'invalid match entry: ' . $m];
            $match[] = $v;
        }
        if (!$match) return ['ok' => false, 'error' => 'at least one match entry required'];

        $resp = bind_agent('/dns/acls/create', 'POST', ['name' => $name, 'match' => $match]);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    'update_acl' => function (array $p, array $u): array {
        $name = trim((string)($p['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) return ['ok' => false, 'error' => 'invalid ACL name'];
        if (in_array(strtolower($name), ['any','none','localhost','localnets'], true)) {
            return ['ok' => false, 'error' => 'cannot edit built-in ACL'];
        }
        $rawMatch = $p['match'] ?? [];
        if (is_string($rawMatch)) {
            $rawMatch = preg_split('/[\r\n,]+/', $rawMatch) ?: [];
        }
        $match = [];
        foreach ((array)$rawMatch as $m) {
            $v = bind_acls_validate_entry((string)$m);
            if ($v === null) return ['ok' => false, 'error' => 'invalid match entry: ' . $m];
            $match[] = $v;
        }
        if (!$match) return ['ok' => false, 'error' => 'at least one match entry required'];

        $resp = bind_agent('/dns/acls/update?name=' . urlencode($name), 'PUT', ['match' => $match]);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    'remove_acl' => function (array $p, array $u): array {
        $name = trim((string)($p['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) return ['ok' => false, 'error' => 'invalid ACL name'];
        if (in_array(strtolower($name), ['any','none','localhost','localnets'], true)) {
            return ['ok' => false, 'error' => 'cannot remove built-in ACL'];
        }
        $resp = bind_agent('/dns/acls/remove?name=' . urlencode($name), 'DELETE');
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
]);

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1200px;margin:0 auto">

<?php bind_page_header(
    'Access Control Lists',
    'Named ACL groups referenced by allow-query, allow-recursion, allow-transfer, etc. Built-ins are read-only; custom ACLs are CRUD.',
    $icons['dnssec']
); ?>

<?php bind_phase_card(1,
    'Manage custom ACL groups in named.conf.options. Used to gate query/recursion/transfer scopes.',
    [
        '/api/dns/v1/bind/acls/load (GET)',
        '/api/dns/v1/bind/acls/save (POST)',
    ]
); ?>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Built-in ACLs</span></div>
  <div id="builtin-acls" style="padding:1rem"><p class="ec2-loading">Loading…</p></div>
</div>

<div class="card">
  <div class="card-header">
    <span>Custom ACLs</span>
    <button id="btn-new-acl" class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="openAclEditor(null)">New ACL</button>
  </div>
  <div id="custom-acls" style="padding:1rem"><p class="ec2-loading">Loading…</p></div>
</div>

<div id="acl-editor" class="card" style="margin-top:1rem;display:none">
  <div class="card-header"><span id="acl-editor-title">New ACL</span></div>
  <div style="padding:1rem;font-size:.85rem">
    <label>ACL name <input type="text" id="acl-name" class="ec2-input" pattern="[A-Za-z0-9_\-]{1,64}" required></label>
    <div style="margin-top:.6rem">
      <label>Match list (one per line) — IP, IP/CIDR, ACL name, or any/none/localhost/localnets. Prefix with <code>!</code> to negate.</label>
      <textarea id="acl-match" class="ec2-input" rows="6" style="font-family:var(--mono);font-size:.78rem;width:100%" placeholder="10.0.0.0/8&#10;192.168.0.0/16&#10;!10.0.99.0/24"></textarea>
    </div>
    <div style="margin-top:.6rem;display:flex;gap:.5rem">
      <button id="btn-save-acl" class="ec2-btn ec2-btn-primary" onclick="saveAcl()">Save ACL</button>
      <button class="ec2-btn" onclick="closeAclEditor()">Cancel</button>
    </div>
  </div>
</div>

</main>

<script>
async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false,error:e.message}; }
}
function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

let aclState = { editing: null, custom: [] };

async function loadAcls(){
    const r = await dnsPost('load');
    if (!r || !r.ok){
        document.getElementById('custom-acls').innerHTML =
            '<p class="ec2-empty" style="color:#dc2626">' + esc((r && r.error) || 'load failed') + '</p>';
        return;
    }
    const cfg = r.config || {};

    const bi = cfg.builtin || [];
    document.getElementById('builtin-acls').innerHTML = bi.length
        ? '<table style="width:100%;font-size:.85rem"><thead><tr><th style="text-align:left">Name</th><th style="text-align:left">Description</th></tr></thead><tbody>'
            + bi.map(a => '<tr><td style="font-weight:600">' + esc(a.name) + '</td><td>' + esc(a.desc) + '</td></tr>').join('')
            + '</tbody></table>'
        : '<p class="ec2-empty">None.</p>';

    const cu = cfg.custom || [];
    aclState.custom = cu;
    document.getElementById('custom-acls').innerHTML = cu.length
        ? '<table style="width:100%;font-size:.85rem"><thead><tr><th style="text-align:left">Name</th><th>Match list</th><th></th></tr></thead><tbody>'
            + cu.map(a => '<tr><td style="font-weight:600">' + esc(a.name) + '</td><td style="font-family:var(--mono);font-size:.78rem">' + esc((a.match || []).join('; ')) + '</td><td style="text-align:right"><button class="ec2-btn ec2-btn-sm" onclick="openAclEditor(\'' + esc(a.name) + '\')">Edit</button> <button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="removeAcl(\'' + esc(a.name) + '\')">Remove</button></td></tr>').join('')
            + '</tbody></table>'
        : '<p class="ec2-empty">No custom ACLs configured.</p>';
}

function openAclEditor(name){
    aclState.editing = name;
    const ed = document.getElementById('acl-editor');
    const title = document.getElementById('acl-editor-title');
    const nameEl = document.getElementById('acl-name');
    const matchEl = document.getElementById('acl-match');
    if (name){
        const a = aclState.custom.find(x => x.name === name);
        title.textContent = 'Edit ACL: ' + name;
        nameEl.value = name;
        nameEl.readOnly = true;
        matchEl.value = (a && a.match || []).join('\n');
    } else {
        title.textContent = 'New ACL';
        nameEl.value = '';
        nameEl.readOnly = false;
        matchEl.value = '';
    }
    ed.style.display = '';
    nameEl.focus();
}

function closeAclEditor(){
    aclState.editing = null;
    document.getElementById('acl-editor').style.display = 'none';
}

async function saveAcl(){
    const name = (document.getElementById('acl-name').value || '').trim();
    const match = (document.getElementById('acl-match').value || '').split(/\r?\n/).map(s => s.trim()).filter(Boolean);
    if (!name){ alert('ACL name is required'); return; }
    if (!match.length){ alert('Match list cannot be empty'); return; }
    const btn = document.getElementById('btn-save-acl');
    btn.disabled = true;
    const action = aclState.editing ? 'update_acl' : 'create_acl';
    const body = { name: name };
    body.match = match.join('\n');
    const r = await dnsPost(action, body);
    btn.disabled = false;
    if (!r || !r.ok){
        alert('Save failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    closeAclEditor();
    await loadAcls();
}

async function removeAcl(name){
    if (!confirm('Remove ACL ' + name + '?')) return;
    const r = await dnsPost('remove_acl', {name: name});
    if (!r || !r.ok){
        alert('Remove failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    await loadAcls();
}

window.addEventListener('load', loadAcls);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

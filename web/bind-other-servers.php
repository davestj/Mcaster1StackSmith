<?php
/**
 * BIND9 Other DNS Servers — Webmin parity page.
 *
 * Lists upstream forwarders ("forwarders { ... };") and master/slave masters
 * blocks parsed out of /etc/bind/named.conf.options. Card-per-server UI.
 *
 * Phase 1 scaffold — backend wiring lands in Phase 8 alongside the rest of
 * the named.conf.options stanza editors. Everything here renders against a
 * stub config object until /dns/config/other-servers is implemented.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND Other Servers';

require_once __DIR__ . '/app/inc/bind-shared.php';

bind_handle_ajax([
    'load' => function (array $p, array $u): array {
        // Forwarders + masters blocks both come from named.conf.options.
        // Two parallel agent calls; either being reachable lets us partial-render.
        $fwd = bind_agent('/dns/forwarders/list');
        $mst = bind_agent('/dns/masters/list');
        if (!is_array($fwd)) {
            return ['ok' => false, 'error' => 'agent unreachable'];
        }
        if (isset($fwd['error'])) {
            return ['ok' => false, 'error' => (string)$fwd['error']];
        }
        $ips = $fwd['forwarders'] ?? [];
        $list = [];
        foreach ($ips as $ip) {
            $list[] = ['address' => $ip, 'port' => 53];
        }
        $masters = [];
        if (is_array($mst) && empty($mst['error']) && isset($mst['masters'])) {
            foreach ((array)$mst['masters'] as $m) {
                $masters[] = [
                    'name' => (string)($m['name'] ?? ''),
                    'ips'  => array_values(array_filter((array)($m['ips'] ?? []), 'is_string')),
                ];
            }
        }
        return [
            'ok'     => true,
            'config' => [
                'forwarders' => $list,
                'masters'    => $masters,
            ],
        ];
    },
    'add_forwarder' => function (array $p, array $u): array {
        $ip = trim((string)($p['ip'] ?? ''));
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'error' => 'invalid IP'];
        }
        $resp = bind_agent('/dns/forwarders/add', 'POST', ['ip' => $ip]);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    'remove_forwarder' => function (array $p, array $u): array {
        $ip = trim((string)($p['ip'] ?? ''));
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'error' => 'invalid IP'];
        }
        $resp = bind_agent('/dns/forwarders/remove?ip=' . urlencode($ip), 'DELETE');
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    'list_masters' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/masters/list');
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    'create_masters' => function (array $p, array $u): array {
        $name = trim((string)($p['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) {
            return ['ok' => false, 'error' => 'invalid name (letters/digits/_/- up to 64 chars)'];
        }
        $rawIps = $p['ips'] ?? '';
        $list = is_array($rawIps) ? $rawIps : (preg_split('/[\r\n,;\s]+/', (string)$rawIps) ?: []);
        $clean = [];
        foreach ($list as $ip) {
            $ip = trim((string)$ip);
            if ($ip === '') continue;
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                return ['ok' => false, 'error' => 'invalid IP: ' . $ip];
            }
            $clean[] = $ip;
        }
        if (empty($clean)) return ['ok' => false, 'error' => 'at least one IP is required'];
        $resp = bind_agent('/dns/masters/create', 'POST', ['name' => $name, 'ips' => $clean]);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    'remove_masters' => function (array $p, array $u): array {
        $name = trim((string)($p['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) {
            return ['ok' => false, 'error' => 'invalid name'];
        }
        $resp = bind_agent('/dns/masters/remove?block_name=' . urlencode($name), 'DELETE');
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
    'Other DNS Servers',
    'Trusted upstream forwarders and master/slave server lists referenced from named.conf.options. Mirrors the Webmin "Other DNS Servers" panel.',
    $icons['hub']
); ?>

<?php bind_phase_card(1,
    'List, add, edit, and remove entries in the global forwarders block plus any masters lists used by secondary zones.',
    [
        '/api/dns/v1/bind/other-servers/load (GET)',
        '/api/dns/v1/bind/other-servers/save (POST)',
    ]
); ?>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header">
    <span>Masters Lists</span>
    <button class="ec2-btn ec2-btn-sm" onclick="loadOtherServers()">Refresh</button>
  </div>
  <div style="padding:.75rem 1rem;border-bottom:1px solid var(--border, #e5e7eb);display:grid;grid-template-columns:1fr 2fr auto;gap:.5rem;align-items:flex-end">
    <label style="font-size:.78rem">Name <input id="new-master-name" type="text" class="ec2-input" pattern="[A-Za-z0-9_\-]{1,64}" placeholder="e.g. mc1-secondaries"></label>
    <label style="font-size:.78rem">IPs (one per line) <textarea id="new-master-ips" class="ec2-input" rows="2" style="font-family:var(--mono);font-size:.78rem" placeholder="51.79.158.10&#10;15.204.91.208"></textarea></label>
    <button id="btn-add-master" class="ec2-btn ec2-btn-primary ec2-btn-sm" onclick="addMasters()">Add masters</button>
  </div>
  <div id="masters-cards" style="padding:1rem;display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:.75rem">
    <p class="ec2-loading">Loading masters…</p>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <span>Forwarders</span>
  </div>
  <div style="padding:.75rem 1rem;border-bottom:1px solid var(--border, #e5e7eb);display:flex;gap:.5rem;align-items:center">
    <input id="new-fwd-ip" type="text" class="ec2-input" placeholder="Forwarder IP (v4 or v6)" style="flex:1;max-width:300px">
    <button id="btn-add-fwd" class="ec2-btn ec2-btn-primary ec2-btn-sm" onclick="addForwarder()">Add forwarder</button>
  </div>
  <div id="forwarders-cards" style="padding:1rem;display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:.75rem">
    <p class="ec2-loading">Loading forwarders…</p>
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

async function loadOtherServers(){
    const r = await dnsPost('load');
    const fwdEl = document.getElementById('forwarders-cards');
    const mstEl = document.getElementById('masters-cards');
    if (!r || !r.ok){
        const msg = '<p class="ec2-empty" style="color:#dc2626">' + esc((r && r.error) || 'load failed') + '</p>';
        fwdEl.innerHTML = msg; mstEl.innerHTML = msg;
        return;
    }
    const cfg = r.config || {};
    const fwd = cfg.forwarders || [];
    const masters = cfg.masters || [];

    if (!fwd.length){
        fwdEl.innerHTML = '<p class="ec2-empty">No forwarders configured. Add one above.</p>';
    } else {
        fwdEl.innerHTML = fwd.map(s => (
            '<div class="card" style="padding:.75rem"><div style="font-weight:600">' + esc(s.address) + '</div>'
            + '<div style="font-size:.78rem;color:var(--text-secondary)">port ' + esc(s.port || 53) + '</div>'
            + '<div style="margin-top:.4rem"><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="removeForwarder(\'' + esc(s.address) + '\')">Remove</button></div></div>'
        )).join('');
    }

    if (!masters.length){
        mstEl.innerHTML = '<p class="ec2-empty">No masters lists declared. Add one above.</p>';
    } else {
        mstEl.innerHTML = masters.map(m => {
            const ips = (m.ips || []).map(i => '<li style="font-family:var(--mono);font-size:.78rem">' + esc(i) + '</li>').join('');
            return '<div class="card" style="padding:.75rem">'
                + '<div style="font-weight:600">' + esc(m.name) + '</div>'
                + '<ul style="margin:.4rem 0;padding-left:1.1rem">' + (ips || '<li style="color:var(--text-secondary)">(no IPs)</li>') + '</ul>'
                + '<div style="margin-top:.4rem"><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="removeMasters(\'' + esc(m.name) + '\')">Remove</button></div>'
                + '</div>';
        }).join('');
    }
}

async function addMasters(){
    const name = (document.getElementById('new-master-name').value || '').trim();
    const ips  = (document.getElementById('new-master-ips').value || '').trim();
    if (!name){ alert('Masters name is required'); return; }
    if (!/^[A-Za-z0-9_\-]{1,64}$/.test(name)){ alert('Invalid masters name'); return; }
    if (!ips){ alert('At least one IP is required'); return; }
    const btn = document.getElementById('btn-add-master');
    btn.disabled = true;
    const r = await dnsPost('create_masters', {name: name, ips: ips});
    btn.disabled = false;
    if (!r || !r.ok){
        alert('Add failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    document.getElementById('new-master-name').value = '';
    document.getElementById('new-master-ips').value  = '';
    await loadOtherServers();
}

async function removeMasters(name){
    if (!confirm('Remove masters block "' + name + '"? Zones referencing it will need updating.')) return;
    const r = await dnsPost('remove_masters', {name: name});
    if (!r || !r.ok){
        alert('Remove failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    await loadOtherServers();
}

async function addForwarder(){
    const ip = (document.getElementById('new-fwd-ip').value || '').trim();
    if (!ip) return;
    const btn = document.getElementById('btn-add-fwd');
    btn.disabled = true;
    const r = await dnsPost('add_forwarder', {ip: ip});
    btn.disabled = false;
    if (!r || !r.ok){
        alert('Add failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    document.getElementById('new-fwd-ip').value = '';
    await loadOtherServers();
}

async function removeForwarder(ip){
    if (!confirm('Remove forwarder ' + ip + '?')) return;
    const r = await dnsPost('remove_forwarder', {ip: ip});
    if (!r || !r.ok){
        alert('Remove failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    await loadOtherServers();
}

window.addEventListener('load', loadOtherServers);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

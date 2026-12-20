<?php
$page_id    = 'podaf';
$page_title = 'PODAF — Hubs';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">

<div class="page-header">
    <h1>PODAF Hubs</h1>
    <p>BackDraft hub endpoints this StackSmith instance syncs with. Agents report to a hub, StackSmith aggregates across hubs.</p>
</div>

<div class="ec2-action-bar" style="margin-bottom:1rem">
    <div class="ec2-action-left">
        <button class="ec2-btn ec2-btn-primary" onclick="openHubModal()">Add Hub</button>
    </div>
    <div class="ec2-action-right">
        <a href="/podaf.php" class="ec2-btn">← Back</a>
        <button class="ec2-btn" onclick="loadHubs()">Refresh</button>
    </div>
</div>

<div class="ec2-panel">
    <div class="ec2-panel-body" style="padding:0">
        <table class="ec2-table" id="hubs-tbl">
            <thead><tr><th>Name</th><th>Base URL</th><th>Env</th><th>Enabled</th><th>Last Synced</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody><tr><td colspan="7" style="text-align:center;color:#888">Loading…</td></tr></tbody>
        </table>
    </div>
</div>

<!-- Hub modal -->
<div id="hub-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:999;align-items:center;justify-content:center">
    <div style="background:#fff;border-radius:8px;padding:1.5rem;width:min(520px,95vw)">
        <h2 id="hub-modal-title">Add Hub</h2>
        <input type="hidden" id="hub-id">
        <div class="ec2-form-row"><label>Name</label><input id="hub-name" placeholder="mc1desktop" required></div>
        <div class="ec2-form-row"><label>Base URL</label><input id="hub-url" placeholder="https://backdraft.mcaster1.local:8832" required></div>
        <div class="ec2-form-row"><label>Environment</label>
            <select id="hub-env">
                <option value="homelab">homelab</option>
                <option value="dev">dev</option>
                <option value="staging">staging</option>
                <option value="prod">prod</option>
            </select>
        </div>
        <div class="ec2-form-row"><label><input type="checkbox" id="hub-enabled" checked> Enabled</label></div>
        <div style="display:flex;gap:.5rem;justify-content:flex-end;margin-top:1rem">
            <button class="ec2-btn" onclick="closeHubModal()">Cancel</button>
            <button class="ec2-btn ec2-btn-primary" onclick="saveHub()">Save</button>
        </div>
    </div>
</div>

<script>
function apiGet(a,p){return fetch('/api/podaf/v1/?'+new URLSearchParams(Object.assign({action:a},p||{})),{credentials:'same-origin'}).then(r=>r.json());}
function apiPost(a,p){return fetch('/api/podaf/v1/',{method:'POST',credentials:'same-origin',body:new URLSearchParams(Object.assign({action:a},p||{}))}).then(r=>r.json());}

function loadHubs() {
    apiGet('hubs').then(r => {
        const tb = document.querySelector('#hubs-tbl tbody');
        if (!r || !r.hubs || !r.hubs.length) {
            tb.innerHTML = '<tr><td colspan="7" style="text-align:center;color:#888">No hubs registered.</td></tr>';
            return;
        }
        tb.innerHTML = r.hubs.map(h =>
            '<tr>' +
            '<td><strong>' + h.name + '</strong></td>' +
            '<td><code>' + h.base_url + '</code></td>' +
            '<td>' + h.environment + '</td>' +
            '<td>' + (h.enabled ? 'Yes' : 'No') + '</td>' +
            '<td>' + (h.last_synced_at || '—') + '</td>' +
            '<td><span class="ec2-badge ec2-badge-' + (h.last_sync_status || 'pending') + '">' + (h.last_sync_status || 'pending') + '</span></td>' +
            '<td>' +
              '<button class="ec2-btn ec2-btn-sm" onclick="syncHub(' + h.id + ')">Sync</button> ' +
              '<button class="ec2-btn ec2-btn-sm" onclick="editHub(' + h.id + ')">Edit</button> ' +
              '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteHub(' + h.id + ',\'' + h.name + '\')">Delete</button>' +
            '</td>' +
            '</tr>'
        ).join('');
    });
}

function openHubModal() {
    document.getElementById('hub-modal-title').textContent = 'Add Hub';
    ['hub-id','hub-name','hub-url'].forEach(id => document.getElementById(id).value='');
    document.getElementById('hub-env').value='homelab';
    document.getElementById('hub-enabled').checked=true;
    document.getElementById('hub-modal').style.display='flex';
}
function closeHubModal() { document.getElementById('hub-modal').style.display='none'; }
function editHub(id) {
    apiGet('hub-get', {id}).then(h => {
        if (!h || !h.id) { alert('Load failed'); return; }
        document.getElementById('hub-modal-title').textContent = 'Edit Hub: ' + h.name;
        document.getElementById('hub-id').value = h.id;
        document.getElementById('hub-name').value = h.name;
        document.getElementById('hub-url').value = h.base_url;
        document.getElementById('hub-env').value = h.environment;
        document.getElementById('hub-enabled').checked = !!h.enabled;
        document.getElementById('hub-modal').style.display = 'flex';
    });
}
function saveHub() {
    const payload = {
        id:          document.getElementById('hub-id').value,
        name:        document.getElementById('hub-name').value.trim(),
        base_url:    document.getElementById('hub-url').value.trim(),
        environment: document.getElementById('hub-env').value,
        enabled:     document.getElementById('hub-enabled').checked ? 1 : 0,
    };
    if (!payload.name || !payload.base_url) { alert('Name + URL required'); return; }
    apiPost('hub-save', payload).then(r => {
        if (r && r.ok) { closeHubModal(); loadHubs(); }
        else { alert((r && r.error) || 'Save failed'); }
    });
}
function syncHub(id) { apiPost('hub-sync', {id}).then(r => { alert(r && r.note ? r.note : 'Synced'); loadHubs(); }); }
function deleteHub(id, name) {
    if (!confirm('Remove hub "' + name + '"?')) return;
    apiPost('hub-delete', {id}).then(() => loadHubs());
}
loadHubs();
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

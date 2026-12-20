<?php
$page_id = 'vms'; $page_title = 'Instance Types';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-topbar">
    <h1 class="ec2-title"><svg class="si-title" viewBox="0 0 28 28"><rect x="3" y="5" width="22" height="6" rx="2" fill="url(#gTTeal)"/><rect x="3" y="13" width="16" height="5" rx="2" fill="url(#gTTeal)" opacity=".65"/><rect x="3" y="20" width="10" height="4" rx="2" fill="url(#gTTeal)" opacity=".35"/><defs><linearGradient id="gTTeal" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#2dd4bf"/><stop offset="1" stop-color="#0d9488"/></linearGradient></defs></svg>Instance Types</h1>
</div>
<div class="ec2-action-bar"><div class="ec2-action-right"><button class="ec2-btn ec2-btn-primary" onclick="showAddForm()">Create instance type</button></div></div>
<div id="add-form" style="display:none" class="ec2-form-card"></div>
<div class="ec2-grid-container"><div id="types-table"><p class="ec2-loading">Loading...</p></div></div>

<script src="/app/js/vms-icons.js"></script>
<script src="/app/js/vms-core.js"></script>
<script>
function loadTypes() {
    vmApi('instance-sizes').then(function(rows) {
        if (!rows || !Array.isArray(rows)) rows = [];
        if (!rows.length) { document.getElementById('types-table').innerHTML = '<p class="ec2-muted" style="padding:1rem">No instance types defined.</p>'; return; }
        var html = '<table class="ec2-grid"><tr><th>Type</th><th>Label</th><th>vCPU</th><th>RAM</th><th>Storage</th><th>Use Case</th><th>Actions</th></tr>';
        rows.forEach(function(s) {
            html += '<tr><td class="ec2-mono"><strong>' + esc(s.name) + '</strong></td><td>' + esc(s.label) + '</td>'
                + '<td>' + s.vcpu + '</td><td>' + Math.round(s.mem_mb / 1024) + 'G</td><td>' + s.disk_gb + 'G</td>'
                + '<td style="font-size:.82em">' + esc(s.recommended_for || '') + '</td>'
                + '<td><button class="ec2-btn ec2-btn-sm" onclick="editType(' + s.id + ',' + s.vcpu + ',' + s.mem_mb + ',' + s.disk_gb + ',\'' + esc(s.recommended_for || '') + '\')">Edit</button> '
                + '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteType(' + s.id + ',\'' + esc(s.name) + '\')">Delete</button></td></tr>';
        });
        document.getElementById('types-table').innerHTML = html + '</table>';
    });
}
function showAddForm() {
    var el = document.getElementById('add-form'); el.style.display = 'block';
    el.innerHTML = '<div class="ec2-form-row-3"><div><label>Name</label><input id="sz-name" class="ec2-input" placeholder="mc1.medium"></div><div><label>Label</label><input id="sz-label" class="ec2-input"></div><div><label>Use Case</label><input id="sz-rec" class="ec2-input"></div></div>'
        + '<div class="ec2-form-row-3"><div><label>vCPU</label><input id="sz-vcpu" class="ec2-input" type="number" value="2"></div><div><label>RAM (MB)</label><input id="sz-mem" class="ec2-input" type="number" value="4096" step="1024"></div><div><label>Disk (GB)</label><input id="sz-disk" class="ec2-input" type="number" value="40"></div></div>'
        + '<div class="ec2-form-actions"><button class="ec2-btn ec2-btn-primary" onclick="submitAdd()">Create</button> <button class="ec2-btn" onclick="document.getElementById(\'add-form\').style.display=\'none\'">Cancel</button></div>';
}
function submitAdd() {
    vmPost('add-size', { name: document.getElementById('sz-name').value, label: document.getElementById('sz-label').value, vcpu: document.getElementById('sz-vcpu').value, mem_mb: document.getElementById('sz-mem').value, disk_gb: document.getElementById('sz-disk').value, recommended_for: document.getElementById('sz-rec').value }).then(function(d) {
        ssToast(d.message || d.error, d.error ? 'error' : 'success'); document.getElementById('add-form').style.display = 'none'; loadTypes();
    });
}
function editType(id, v, m, d, r) {
    var nv = prompt('vCPU:', v); if (!nv) return;
    var nm = prompt('RAM (MB):', m); if (!nm) return;
    var nd = prompt('Disk (GB):', d); if (!nd) return;
    var nr = prompt('Use Case:', r); if (nr === null) return;
    vmPost('update-size', { id: id, vcpu: nv, mem_mb: nm, disk_gb: nd, recommended_for: nr }).then(function(d2) { ssToast(d2.message || d2.error, d2.error ? 'error' : 'success'); loadTypes(); });
}
function deleteType(id, name) {
    if (!confirm('Delete "' + name + '"?')) return;
    vmPost('delete-size', { id: id }).then(function(d) { ssToast(d.message || d.error, d.error ? 'error' : 'success'); loadTypes(); });
}
window.addEventListener('load', loadTypes);
</script>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

<?php
$page_id = 'vms'; $page_title = 'Launch Instance';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-topbar">
    <h1 class="ec2-title"><svg class="si-title" viewBox="0 0 28 28"><path d="M14 2L4 8v12l10 6 10-6V8L14 2z" fill="url(#gTLnch)" opacity=".85"/><path d="M11 10l8 4-8 4V10z" fill="#fff"/><defs><linearGradient id="gTLnch" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#4ade80"/><stop offset="1" stop-color="#16a34a"/></linearGradient></defs></svg>Launch Instance</h1>
</div>

<div class="ec2-form-card" style="max-width:700px">
    <form id="create-vm-form" onsubmit="return submitLaunch(event)">
        <div class="ec2-form-row"><label>Hypervisor</label><select id="cv-host" class="ec2-input" required><option value="">Loading...</option></select></div>
        <div class="ec2-form-row"><label>Instance Name</label><input id="cv-name" class="ec2-input" placeholder="my-vm.bthlcorp.local" required></div>
        <div class="ec2-form-row"><label>MC1M Image</label><select id="cv-template" class="ec2-input"><option value="">None (blank disk)</option></select></div>
        <div class="ec2-form-row"><label>Instance Type</label><select id="cv-size" class="ec2-input" onchange="applySizePreset()"><option value="">Custom</option></select></div>
        <div class="ec2-form-row"><label>Key Pair <span style="font-size:.75rem;color:var(--text-secondary)">(for SSH access)</span></label>
            <div style="display:flex;gap:.5rem;align-items:center">
                <select id="cv-keypair" class="ec2-input" style="flex:1"><option value="">No key pair (use password)</option></select>
                <a href="/key-pairs.php" class="ec2-btn ec2-btn-sm" target="_blank" style="white-space:nowrap">Manage Keys</a>
            </div>
        </div>
        <div class="ec2-form-row"><label>Remote Access</label>
            <div style="display:flex;gap:1rem;font-size:.85rem">
                <label><input type="radio" name="cv-access" value="ssh" checked> SSH (Linux)</label>
                <label><input type="radio" name="cv-access" value="rdp"> RDP (Windows)</label>
            </div>
        </div>
        <div class="ec2-form-row-3">
            <div><label>vCPU</label><input id="cv-cpu" class="ec2-input" type="number" value="4" min="1"></div>
            <div><label>RAM (GB)</label><input id="cv-mem" class="ec2-input" type="number" value="8" min="1"></div>
            <div><label>Storage (GB)</label><input id="cv-disk" class="ec2-input" type="number" value="80" min="10"></div>
        </div>
        <div class="ec2-form-actions">
            <button type="submit" class="ec2-btn ec2-btn-primary"><svg class="si-btn" viewBox="0 0 20 20" style="color:#fff"><path d="M10 2l-7 4.5v7L10 18l7-4.5v-7L10 2z" fill="none" stroke="currentColor" stroke-width="1.4"/><path d="M8 7l5 3-5 3V7z" fill="currentColor"/></svg>Launch instance</button>
            <span id="cv-status"></span>
        </div>
    </form>
</div>

<script src="/app/js/vms-icons.js"></script>
<script src="/app/js/vms-core.js"></script>
<script>
function loadDropdowns() {
    vmApi('hosts').then(function(d) {
        if (!d || !d.hosts) return;
        var sel = document.getElementById('cv-host');
        sel.innerHTML = '<option value="">Select hypervisor...</option>';
        d.hosts.forEach(function(h) {
            if (h.status === 'online') sel.innerHTML += '<option value="' + esc(h.name) + '">' + esc(h.name) + ' (' + esc(h.dns) + ')</option>';
        });
    });
    vmApi('templates').then(function(rows) {
        if (!rows || !Array.isArray(rows)) return;
        var sel = document.getElementById('cv-template');
        sel.innerHTML = '<option value="">None (blank disk)</option>';
        rows.forEach(function(t) { sel.innerHTML += '<option value="' + esc(t.name) + '">' + esc(t.name) + ' (' + esc(t.os_family) + ')</option>'; });
        // Pre-select from URL param
        var params = new URLSearchParams(window.location.search);
        var mc1m = params.get('mc1m');
        if (mc1m) sel.value = mc1m;
    });
    // Load key pairs
    fetch('/api/key-pairs/v1/index.php?action=list', {credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d) {
        if (!d || !d.keys) return;
        var sel = document.getElementById('cv-keypair');
        sel.innerHTML = '<option value="">No key pair (use password)</option>';
        d.keys.forEach(function(k) {
            sel.innerHTML += '<option value="' + k.id + '">' + esc(k.name) + ' (' + k.key_type + ' — ' + k.fingerprint.substring(0,20) + '...)</option>';
        });
    }).catch(function(){});

    vmApi('instance-sizes').then(function(rows) {
        if (!rows || !Array.isArray(rows)) return;
        var sel = document.getElementById('cv-size');
        sel.innerHTML = '<option value="">Custom</option>';
        rows.forEach(function(s) {
            sel.innerHTML += '<option value="' + s.id + '" data-cpu="' + s.vcpu + '" data-mem="' + Math.round(s.mem_mb / 1024) + '" data-disk="' + s.disk_gb + '">'
                + esc(s.name) + ' (' + s.vcpu + ' CPU / ' + Math.round(s.mem_mb / 1024) + 'G / ' + s.disk_gb + 'G)</option>';
        });
    });
}

function applySizePreset() {
    var s = document.getElementById('cv-size'), o = s.options[s.selectedIndex];
    if (o.dataset.cpu) {
        document.getElementById('cv-cpu').value = o.dataset.cpu;
        document.getElementById('cv-mem').value = o.dataset.mem;
        document.getElementById('cv-disk').value = o.dataset.disk;
    }
}

function submitLaunch(e) {
    e.preventDefault();
    var st = document.getElementById('cv-status');
    st.textContent = 'Launching...'; st.className = '';
    vmPost('create-vm', {
        host: document.getElementById('cv-host').value,
        name: document.getElementById('cv-name').value,
        template: document.getElementById('cv-template').value,
        cpu: document.getElementById('cv-cpu').value,
        mem_gb: document.getElementById('cv-mem').value,
        disk_gb: document.getElementById('cv-disk').value,
        key_pair_id: document.getElementById('cv-keypair').value,
        access_type: document.querySelector('input[name="cv-access"]:checked').value
    }).then(function(d) {
        if (d.error) { st.textContent = d.error; st.className = 'ec2-danger'; }
        else { st.textContent = d.output || d.message || 'Launched'; st.className = 'ec2-success'; ssToast('Instance launched', 'success'); }
    });
    return false;
}

// Init called from post-footer script
</script>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>loadDropdowns();</script>

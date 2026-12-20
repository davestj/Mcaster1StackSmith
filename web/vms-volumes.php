<?php
$page_id = 'vms'; $page_title = 'Volumes';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>

<!-- ===== MAIN CONTENT ===== -->
<main class="ec2-main">

<!-- ==================== VOLUMES LIST ==================== -->
<div id="view-list">
    <div class="ec2-topbar">
        <h1 class="ec2-title"><svg class="si-title" viewBox="0 0 24 24"><ellipse cx="12" cy="8" rx="9" ry="4.5" fill="url(#gDiskT)"/><path d="M3 8v5c0 2.5 4 4.5 9 4.5s9-2 9-4.5V8" fill="none" stroke="url(#gDiskT)" stroke-width="2"/><path d="M3 13v4.5c0 2.5 4 4.5 9 4.5s9-2 9-4.5V13" fill="none" stroke="url(#gDiskT)" stroke-width="2" opacity=".5"/><defs><linearGradient id="gDiskT" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#fbbf24"/><stop offset="1" stop-color="#d97706"/></linearGradient></defs></svg>MC1Vol Volumes <span class="ec2-count" id="vol-count">(0)</span></h1>
    </div>

    <div class="ec2-action-bar">
        <div class="ec2-action-left">
            <button class="ec2-btn ec2-btn-primary" onclick="showCreateModal()">Create volume</button>
            <button class="ec2-btn" id="btn-attach" disabled onclick="showAttachModal()">Attach</button>
            <button class="ec2-btn" id="btn-detach" disabled onclick="doDetach()">Detach</button>
            <button class="ec2-btn" id="btn-resize" disabled onclick="showResizeModal()">Resize</button>
            <button class="ec2-btn ec2-btn-danger" id="btn-delete" disabled onclick="deleteVol()">Delete</button>
        </div>
        <div class="ec2-action-right">
            <button class="ec2-btn ec2-btn-sm" onclick="loadVolumes()">Refresh</button>
        </div>
    </div>

    <div class="ec2-filter-bar">
        <input class="ec2-filter-input" id="vol-filter" placeholder="Filter volumes..." oninput="filterVolumes()">
    </div>

    <div class="ec2-grid-container">
        <div id="vol-table"><p class="ec2-loading">Loading volumes...</p></div>
    </div>

    <!-- Detail Panel -->
    <div class="ec2-detail-panel" id="vol-detail-panel" style="display:none">
        <div class="ec2-detail-header" onclick="toggleDetail()">
            <span id="vol-detail-title">Volume Details</span>
            <span id="vol-detail-toggle">&#9660;</span>
        </div>
        <div class="ec2-detail-body" id="vol-detail-body"></div>
    </div>
</div>

<!-- ==================== CREATE MODAL ==================== -->
<div class="ss-modal" id="modal-create" style="display:none">
    <div class="ss-modal-content" style="max-width:680px">
        <div class="ss-modal-header">
            <h2>Create Volume</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-create')">&times;</button>
        </div>

        <!-- Step 1: Select Hypervisor -->
        <div class="ec2-form-row">
            <label>Target Hypervisor</label>
            <select class="ec2-input" id="create-host" onchange="onHostSelected()">
                <option value="">Select hypervisor...</option>
            </select>
        </div>

        <!-- Step 2: Storage disks (loaded dynamically) -->
        <div id="create-disks-section" style="display:none">
            <label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:.4rem;color:var(--text-primary)">Storage Location</label>
            <div id="create-disks-loading" style="display:none;padding:.5rem 0;font-size:.82rem;color:var(--text-secondary)">Loading storage info...</div>
            <div id="create-disks-list" style="margin-bottom:.75rem"></div>
            <input type="hidden" id="create-storage-path" value="">
        </div>

        <!-- Step 3: Volume details -->
        <div id="create-details-section" style="display:none">
            <div class="ec2-form-row">
                <label>Volume name</label>
                <input class="ec2-input" id="create-name" placeholder="e.g. data-vol-01">
            </div>
            <div class="ec2-form-row">
                <label>Size: <strong id="create-size-label">10</strong> GB</label>
                <input type="range" id="create-size" min="1" max="2000" value="10" style="width:100%;accent-color:var(--primary)" oninput="document.getElementById('create-size-label').textContent=this.value">
                <div style="display:flex;justify-content:space-between;font-size:.72rem;color:var(--text-secondary)">
                    <span>1 GB</span>
                    <span id="create-size-max">2000 GB</span>
                </div>
            </div>
            <div class="ec2-form-row-3">
                <div>
                    <label>Format</label>
                    <select class="ec2-input" id="create-format">
                        <option value="qcow2">qcow2</option>
                        <option value="raw">raw</option>
                        <option value="vhdx">vhdx</option>
                        <option value="vhd">vhd</option>
                        <option value="vmdk">vmdk</option>
                        <option value="vdi">vdi</option>
                    </select>
                </div>
                <div>
                    <label>Thin Provisioned</label>
                    <div style="padding:.45rem 0">
                        <label style="font-weight:400;font-size:.84rem;cursor:pointer"><input type="checkbox" id="create-thin" checked> Allocate on write</label>
                    </div>
                </div>
                <div>
                    <label>Encryption</label>
                    <div style="padding:.45rem 0">
                        <label style="font-weight:400;font-size:.84rem;cursor:pointer"><input type="checkbox" id="create-encrypted"> Encrypt volume</label>
                    </div>
                </div>
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn ec2-btn-primary" onclick="doCreate()">Create volume</button>
                <button class="ec2-btn" onclick="closeModal('modal-create')">Cancel</button>
            </div>
        </div>
    </div>
</div>

<!-- ==================== ATTACH MODAL ==================== -->
<div class="ss-modal" id="modal-attach" style="display:none">
    <div class="ss-modal-content" style="max-width:520px">
        <div class="ss-modal-header">
            <h2>Attach Volume to Instance</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-attach')">&times;</button>
        </div>
        <div class="ec2-form-row">
            <label>Instance ID</label>
            <input class="ec2-input" id="attach-instance" placeholder="e.g. mc1-kube0001a3f2">
        </div>
        <div class="ec2-form-row-3">
            <div>
                <label>Host</label>
                <input class="ec2-input" id="attach-host" placeholder="e.g. mc1-kvm-1">
            </div>
            <div>
                <label>VM Name</label>
                <input class="ec2-input" id="attach-vm" placeholder="e.g. kube-admin">
            </div>
            <div>
                <label>Mount Point</label>
                <input class="ec2-input" id="attach-mount" placeholder="/mnt/data" value="/mnt/vol">
            </div>
        </div>
        <div class="ec2-form-actions">
            <button class="ec2-btn ec2-btn-primary" onclick="doAttach()">Attach</button>
            <button class="ec2-btn" onclick="closeModal('modal-attach')">Cancel</button>
        </div>
    </div>
</div>

<!-- ==================== RESIZE MODAL ==================== -->
<div class="ss-modal" id="modal-resize" style="display:none">
    <div class="ss-modal-content" style="max-width:420px">
        <div class="ss-modal-header">
            <h2>Resize Volume</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-resize')">&times;</button>
        </div>
        <p class="ec2-muted" style="margin-bottom:.75rem">Current size: <strong id="resize-current">-</strong> GB. Volumes can only be expanded.</p>
        <div class="ec2-form-row">
            <label>New size (GB)</label>
            <input class="ec2-input" id="resize-size" type="number" min="1" max="16384">
        </div>
        <div class="ec2-form-actions">
            <button class="ec2-btn ec2-btn-primary" onclick="doResize()">Resize</button>
            <button class="ec2-btn" onclick="closeModal('modal-resize')">Cancel</button>
        </div>
    </div>
</div>

</main>
</div>

<script src="/app/js/vms-icons.js"></script>
<script src="/app/js/vms-core.js"></script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>
var VOL_API = '/api/mc1vol/v1/index.php';
var VMS_HOST_API = '/api/vms/v1/index.php';
var allVolumes = [];
var selectedVol = null;
var cachedHosts = [];
var selectedDiskPath = '';
var selectedHostType = '';

// ── API helpers ──

function volGet(action, params) {
    var url = VOL_API + '?action=' + action;
    if (params) Object.keys(params).forEach(function(k) {
        url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
    });
    return ssApi('GET', url);
}

function volPost(action, body) {
    return fetch(VOL_API + '?action=' + action, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: JSON.stringify(body)
    }).then(function(r) {
        if (r.status === 401) {
            ssToast('Session expired — please re-login', 'error');
            setTimeout(function() { window.location.href = '/login.php'; }, 2000);
            return { error: 'Session expired' };
        }
        return r.json();
    });
}

// ── Helpers ──

function lockIcon(encrypted) {
    if (parseInt(encrypted)) {
        return '<svg class="si-state" viewBox="0 0 16 16"><rect x="3" y="7" width="10" height="7" rx="1.5" fill="#10b981"/><path d="M5.5 7V5a2.5 2.5 0 015 0v2" fill="none" stroke="#10b981" stroke-width="1.5"/><circle cx="8" cy="11" r="1" fill="#fff"/></svg>';
    }
    return '<svg class="si-state" viewBox="0 0 16 16"><rect x="3" y="7" width="10" height="7" rx="1.5" fill="#9ca3af"/><path d="M5.5 7V5a2.5 2.5 0 015 0v2" fill="none" stroke="#9ca3af" stroke-width="1.5" opacity=".5"/></svg>';
}

function statusBadge(status) {
    if (status === 'in-use') return '<span class="ec2-state ec2-state-running">' + IC.running + ' <span>in-use</span></span>';
    if (status === 'available') return '<span class="ec2-state ec2-state-stopped">' + IC.stopped + ' <span>available</span></span>';
    return '<span class="ec2-state ec2-state-pending">' + IC.pending + ' <span>' + esc(status || 'unknown') + '</span></span>';
}

function typeBadge(type) {
    if (type === 'kvm') return '<span style="display:inline-flex;align-items:center;gap:.2rem;font-size:.72rem;font-weight:600;padding:.1rem .4rem;border-radius:3px;background:#dbeafe;color:#1d4ed8">KVM</span>';
    if (type === 'hyperv') return '<span style="display:inline-flex;align-items:center;gap:.2rem;font-size:.72rem;font-weight:600;padding:.1rem .4rem;border-radius:3px;background:#fef3c7;color:#b45309">Hyper-V</span>';
    if (type === 'vbox') return '<span style="display:inline-flex;align-items:center;gap:.2rem;font-size:.72rem;font-weight:600;padding:.1rem .4rem;border-radius:3px;background:#d1fae5;color:#047857">VBox</span>';
    return '<span style="font-size:.72rem">' + esc(type || '') + '</span>';
}

function diskTypeBadge(dtype) {
    dtype = (dtype || '').toLowerCase();
    if (dtype === 'nvme') return '<span style="display:inline-block;font-size:.7rem;font-weight:700;padding:.1rem .35rem;border-radius:3px;background:#c084fc;color:#fff">NVMe</span>';
    if (dtype === 'ssd') return '<span style="display:inline-block;font-size:.7rem;font-weight:700;padding:.1rem .35rem;border-radius:3px;background:#22c55e;color:#fff">SSD</span>';
    if (dtype === 'hdd') return '<span style="display:inline-block;font-size:.7rem;font-weight:700;padding:.1rem .35rem;border-radius:3px;background:#94a3b8;color:#fff">HDD</span>';
    return '<span style="display:inline-block;font-size:.7rem;font-weight:600;padding:.1rem .35rem;border-radius:3px;background:#e2e8f0;color:#475569">' + esc(dtype || 'disk') + '</span>';
}

function usageBar(usedPct) {
    var color = usedPct > 85 ? '#ef4444' : usedPct > 70 ? '#f59e0b' : '#22c55e';
    return '<div style="background:#e2e8f0;border-radius:4px;height:8px;width:100%;overflow:hidden">'
        + '<div style="background:' + color + ';height:100%;width:' + Math.min(usedPct, 100) + '%;border-radius:4px;transition:width .3s"></div></div>';
}

// ── Load & Render ──

function loadVolumes() {
    document.getElementById('vol-table').innerHTML = '<p class="ec2-loading">Loading volumes...</p>';
    volGet('list').then(function(d) {
        if (!d || !d.volumes) { document.getElementById('vol-table').innerHTML = '<p class="ec2-empty">Failed to load volumes.</p>'; return; }
        allVolumes = d.volumes;
        document.getElementById('vol-count').textContent = '(' + d.total + ')';
        renderVolumes(allVolumes);
    });
}

function renderVolumes(volumes) {
    if (!volumes.length) {
        document.getElementById('vol-table').innerHTML = '<p class="ec2-empty">No volumes found. Create one to get started.</p>';
        return;
    }
    var html = '<table class="ec2-grid"><tr><th class="ec2-check-col"></th><th>Name</th><th>Volume ID</th><th>Size</th><th>Format</th><th>Host</th><th>Encryption</th><th>Status</th><th>Instance</th><th>Created</th></tr>';
    volumes.forEach(function(v) {
        var sel = selectedVol && selectedVol.id == v.id;
        html += '<tr class="ec2-row' + (sel ? ' ec2-row-selected' : '') + '" onclick="selectVolume(' + v.id + ')">'
            + '<td class="ec2-check-col"><input type="radio" name="vol-sel"' + (sel ? ' checked' : '') + '></td>'
            + '<td><strong>' + esc(v.name) + '</strong></td>'
            + '<td class="ec2-mono">' + esc(v.volume_id || ('vol-' + String(v.id).padStart(5, '0'))) + '</td>'
            + '<td>' + v.size_gb + ' GB</td>'
            + '<td><code>' + esc(v.format || v.filesystem || 'ext4') + '</code></td>'
            + '<td class="ec2-mono">' + esc(v.host_name || '-') + '</td>'
            + '<td>' + lockIcon(v.encrypted) + (parseInt(v.encrypted) ? ' Encrypted' : ' Unencrypted') + '</td>'
            + '<td>' + statusBadge(v.status) + '</td>'
            + '<td class="ec2-mono">' + esc(v.instance_id || v.instance_name || '-') + '</td>'
            + '<td style="font-size:.78rem">' + esc(v.created_at || '-') + '</td>'
            + '</tr>';
    });
    document.getElementById('vol-table').innerHTML = html + '</table>';
}

function filterVolumes() {
    var q = document.getElementById('vol-filter').value.toLowerCase();
    if (!q) { renderVolumes(allVolumes); return; }
    renderVolumes(allVolumes.filter(function(v) {
        return (v.name || '').toLowerCase().indexOf(q) >= 0
            || (v.instance_id || v.instance_name || '').toLowerCase().indexOf(q) >= 0
            || (v.host_name || '').toLowerCase().indexOf(q) >= 0
            || (v.status || '').toLowerCase().indexOf(q) >= 0;
    }));
}

// ── Selection & Detail ──

function selectVolume(id) {
    selectedVol = allVolumes.find(function(v) { return v.id == id; });
    updateButtons();
    renderVolumes(allVolumes.filter(function(v) {
        var q = document.getElementById('vol-filter').value.toLowerCase();
        if (!q) return true;
        return (v.name || '').toLowerCase().indexOf(q) >= 0 || (v.instance_id || v.instance_name || '').toLowerCase().indexOf(q) >= 0 || (v.status || '').toLowerCase().indexOf(q) >= 0;
    }));
    loadVolumeDetail(id);
}

function updateButtons() {
    var hasVol = !!selectedVol;
    var attached = hasVol && selectedVol.status === 'in-use';
    var available = hasVol && selectedVol.status === 'available';
    document.getElementById('btn-attach').disabled = !available;
    document.getElementById('btn-detach').disabled = !attached;
    document.getElementById('btn-resize').disabled = !hasVol;
    document.getElementById('btn-delete').disabled = !available;
}

function loadVolumeDetail(id) {
    var panel = document.getElementById('vol-detail-panel');
    panel.style.display = 'block';
    document.getElementById('vol-detail-body').innerHTML = '<p class="ec2-loading">Loading details...</p>';

    volGet('get', { id: id }).then(function(d) {
        if (d.error) { document.getElementById('vol-detail-body').innerHTML = '<p class="ec2-empty">' + esc(d.error) + '</p>'; return; }
        var vid = d.volume_id || ('vol-' + String(d.id).padStart(5, '0'));
        document.getElementById('vol-detail-title').textContent = d.name + ' (' + vid + ')';

        var html = '<div class="ec2-detail-grid">';
        html += detailCard(IC.disk, 'Volume ID', vid);
        html += detailCard(IC.server, 'Name', d.name);
        html += detailCard(IC.ram, 'Size', d.size_gb + ' GB');
        html += detailCard(IC.disk, 'Format', (d.format || d.filesystem || 'ext4').toUpperCase());
        html += detailCard(IC.disk, 'Filesystem', (d.filesystem || 'ext4').toUpperCase());
        html += detailCard(IC.shield, 'Encryption', parseInt(d.encrypted) ? 'Encrypted' : 'Unencrypted');

        if (d.vault_path) {
            html += detailCard(IC.shield, 'Vault Path', d.vault_path);
        }

        if (d.host_name) {
            html += detailCard(IC.server, 'Hypervisor', d.host_name);
        }
        if (d.storage_path) {
            html += detailCard(IC.disk, 'Storage Path', d.storage_path);
        }
        if (d.thin_provisioned !== undefined) {
            html += detailCard(IC.disk, 'Provisioning', parseInt(d.thin_provisioned) ? 'Thin' : 'Thick');
        }

        var statusText = d.status || 'unknown';
        html += detailCard(IC.running, 'Status', statusText);

        if (d.instance_id || d.instance_name) {
            html += detailCard(IC.server, 'Instance', d.instance_id || d.instance_name);
            html += detailCard(IC.network, 'Host', d.host || d.host_name || '-');
            html += detailCard(IC.server, 'VM Name', d.vm_name || '-');
            html += detailCard(IC.disk, 'Mount Point', d.mount_point || '-');
        }

        html += detailCard(IC.id, 'Created', d.created_at || '-');
        html += detailCard(IC.id, 'Updated', d.updated_at || '-');
        html += '</div>';

        if (!parseInt(d.encrypted)) {
            html += '<div style="margin-top:1rem"><button class="ec2-btn ec2-btn-sm" onclick="doEncrypt()">Encrypt volume</button></div>';
        }

        document.getElementById('vol-detail-body').innerHTML = html;
    });
}

function detailCard(icon, label, value) {
    return '<div class="ec2-detail-card">' + icon + '<span class="ec2-detail-label">' + esc(label) + '</span><strong style="font-size:.84rem">' + esc(value) + '</strong></div>';
}

function toggleDetail() {
    var body = document.getElementById('vol-detail-body');
    var toggle = document.getElementById('vol-detail-toggle');
    if (body.style.display === 'none') {
        body.style.display = 'block';
        toggle.innerHTML = '&#9660;';
    } else {
        body.style.display = 'none';
        toggle.innerHTML = '&#9654;';
    }
}

// ── Modals ──

function showCreateModal() {
    selectedDiskPath = '';
    selectedHostType = '';
    document.getElementById('create-disks-section').style.display = 'none';
    document.getElementById('create-details-section').style.display = 'none';
    document.getElementById('create-disks-list').innerHTML = '';
    document.getElementById('create-storage-path').value = '';
    document.getElementById('create-name').value = '';
    document.getElementById('create-size').value = '10';
    document.getElementById('create-size-label').textContent = '10';
    document.getElementById('create-thin').checked = true;
    document.getElementById('create-encrypted').checked = false;
    document.getElementById('create-format').value = 'qcow2';

    // Load hosts into dropdown
    loadCreateHosts();
    openModal('modal-create');
}

function loadCreateHosts() {
    var sel = document.getElementById('create-host');
    sel.innerHTML = '<option value="">Loading hypervisors...</option>';

    fetch(VMS_HOST_API + '?action=hosts', { credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(d) {
            if (!d || !d.hosts) { sel.innerHTML = '<option value="">No hosts found</option>'; return; }
            cachedHosts = d.hosts;
            sel.innerHTML = '<option value="">Select hypervisor...</option>';
            d.hosts.forEach(function(h) {
                var badge = h.type === 'kvm' ? '[KVM]' : h.type === 'hyperv' ? '[Hyper-V]' : h.type === 'vbox' ? '[VBox]' : '';
                var statusTag = h.agent ? '' : ' (no agent)';
                var opt = document.createElement('option');
                opt.value = h.name;
                opt.textContent = h.name + ' ' + badge + ' - ' + (h.dns || h.ip) + statusTag;
                opt.disabled = !h.agent;
                sel.appendChild(opt);
            });
        })
        .catch(function() {
            sel.innerHTML = '<option value="">Error loading hosts</option>';
        });
}

function onHostSelected() {
    var hostName = document.getElementById('create-host').value;
    var diskSection = document.getElementById('create-disks-section');
    var detailSection = document.getElementById('create-details-section');

    if (!hostName) {
        diskSection.style.display = 'none';
        detailSection.style.display = 'none';
        return;
    }

    // Find host type for format auto-select
    var host = cachedHosts.find(function(h) { return h.name === hostName; });
    selectedHostType = host ? host.type : 'kvm';

    // Auto-select format based on hypervisor type
    var fmt = document.getElementById('create-format');
    if (selectedHostType === 'hyperv') {
        fmt.value = 'vhdx';
    } else if (selectedHostType === 'vbox') {
        fmt.value = 'vdi';
    } else {
        fmt.value = 'qcow2';
    }

    // Show disks section, load storage
    diskSection.style.display = 'block';
    detailSection.style.display = 'none';
    selectedDiskPath = '';
    document.getElementById('create-storage-path').value = '';
    loadStorageDisks(hostName);
}

function loadStorageDisks(hostName) {
    var list = document.getElementById('create-disks-list');
    var loading = document.getElementById('create-disks-loading');
    list.innerHTML = '';
    loading.style.display = 'block';

    volGet('storage-disks', { host: hostName }).then(function(d) {
        loading.style.display = 'none';

        if (!d || d.error) {
            list.innerHTML = '<div style="padding:.5rem;font-size:.82rem;color:#ef4444">' + esc(d ? d.error : 'Failed to fetch storage') + '</div>';
            return;
        }

        var disks = d.disks || d.mounts || d.storage || [];
        if (!disks.length) {
            list.innerHTML = '<div style="padding:.5rem;font-size:.82rem;color:var(--text-secondary)">No storage disks reported by agent.</div>';
            return;
        }

        var html = '<div style="display:flex;flex-direction:column;gap:.4rem">';
        disks.forEach(function(disk, idx) {
            var totalGb = parseFloat(disk.total_gb || disk.size_gb || 0);
            var usedGb = parseFloat(disk.used_gb || 0);
            var freeGb = parseFloat(disk.free_gb || (totalGb - usedGb));
            var usedPct = totalGb > 0 ? Math.round((usedGb / totalGb) * 100) : 0;
            var isFull = usedPct > 85;
            var mount = disk.mount || disk.mount_point || disk.path || '/';
            var dtype = disk.type || disk.media || 'disk';

            html += '<div class="vol-disk-card' + (isFull ? ' vol-disk-full' : '') + '" data-path="' + esc(mount) + '" data-free="' + freeGb + '" onclick="' + (isFull ? '' : 'selectDisk(this)') + '" style="'
                + 'border:2px solid var(--border-light);border-radius:6px;padding:.6rem .8rem;cursor:' + (isFull ? 'not-allowed' : 'pointer')
                + ';transition:border-color .15s;' + (isFull ? 'opacity:.6;' : '') + '">'
                + '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.35rem">'
                + '<div style="display:flex;align-items:center;gap:.4rem">'
                + '<code style="font-size:.82rem;font-weight:600">' + esc(mount) + '</code> '
                + diskTypeBadge(dtype)
                + '</div>'
                + '<div style="display:flex;align-items:center;gap:.5rem">'
                + (isFull ? '<span style="font-size:.7rem;font-weight:700;padding:.1rem .35rem;border-radius:3px;background:#ef4444;color:#fff">FULL</span>' : '<span style="font-size:.72rem;font-weight:500;color:#22c55e">available</span>')
                + '</div>'
                + '</div>'
                + usageBar(usedPct)
                + '<div style="display:flex;justify-content:space-between;font-size:.72rem;color:var(--text-secondary);margin-top:.25rem">'
                + '<span>' + usedGb.toFixed(1) + ' GB used (' + usedPct + '%)</span>'
                + '<span>' + freeGb.toFixed(1) + ' GB free / ' + totalGb.toFixed(1) + ' GB total</span>'
                + '</div>'
                + '</div>';
        });
        html += '</div>';
        list.innerHTML = html;
    });
}

function selectDisk(el) {
    // Deselect all
    var cards = document.querySelectorAll('.vol-disk-card');
    for (var i = 0; i < cards.length; i++) {
        cards[i].style.borderColor = 'var(--border-light)';
        cards[i].style.background = '';
    }
    // Select this one
    el.style.borderColor = 'var(--primary)';
    el.style.background = 'rgba(0, 82, 204, .04)';
    selectedDiskPath = el.getAttribute('data-path');
    document.getElementById('create-storage-path').value = selectedDiskPath;

    // Update size slider max to available free space
    var freeGb = parseFloat(el.getAttribute('data-free') || 2000);
    var slider = document.getElementById('create-size');
    var maxGb = Math.min(Math.floor(freeGb), 16384);
    slider.max = maxGb > 0 ? maxGb : 1;
    document.getElementById('create-size-max').textContent = maxGb + ' GB';
    if (parseInt(slider.value) > maxGb) {
        slider.value = Math.min(10, maxGb);
        document.getElementById('create-size-label').textContent = slider.value;
    }

    // Show details section
    document.getElementById('create-details-section').style.display = 'block';
    document.getElementById('create-name').focus();
}

function showAttachModal() {
    if (!selectedVol) return;
    openModal('modal-attach');
    document.getElementById('attach-instance').focus();
}

function showResizeModal() {
    if (!selectedVol) return;
    document.getElementById('resize-current').textContent = selectedVol.size_gb;
    document.getElementById('resize-size').value = parseInt(selectedVol.size_gb) + 10;
    document.getElementById('resize-size').min = parseInt(selectedVol.size_gb) + 1;
    openModal('modal-resize');
}

// ── Actions ──

function doCreate() {
    var hostName = document.getElementById('create-host').value;
    var name = document.getElementById('create-name').value.trim();
    if (!name) { ssToast('Name is required', 'error'); return; }
    if (!hostName) { ssToast('Select a hypervisor', 'error'); return; }
    if (!selectedDiskPath) { ssToast('Select a storage location', 'error'); return; }

    var body = {
        host: hostName,
        name: name,
        size_gb: parseInt(document.getElementById('create-size').value) || 10,
        format: document.getElementById('create-format').value,
        path: selectedDiskPath,
        thin: document.getElementById('create-thin').checked,
        encrypted: document.getElementById('create-encrypted').checked
    };

    volPost('create-volume', body).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        closeModal('modal-create');
        ssToast('Volume created: ' + (d.volume_id || d.name) + ' on ' + hostName, 'ok');
        loadVolumes();
    });
}

function deleteVol() {
    if (!selectedVol) return;
    if (!confirm('Delete volume "' + selectedVol.name + '"? This cannot be undone.')) return;
    volPost('delete', { id: selectedVol.id }).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        selectedVol = null;
        document.getElementById('vol-detail-panel').style.display = 'none';
        updateButtons();
        ssToast('Volume deleted', 'ok');
        loadVolumes();
    });
}

function doAttach() {
    if (!selectedVol) return;
    var instId = document.getElementById('attach-instance').value.trim();
    if (!instId) { ssToast('Instance ID is required', 'error'); return; }
    var body = {
        id: selectedVol.id,
        instance_id: instId,
        host: document.getElementById('attach-host').value.trim(),
        vm_name: document.getElementById('attach-vm').value.trim(),
        mount_point: document.getElementById('attach-mount').value.trim() || '/mnt/vol'
    };
    volPost('attach', body).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        closeModal('modal-attach');
        document.getElementById('attach-instance').value = '';
        document.getElementById('attach-host').value = '';
        document.getElementById('attach-vm').value = '';
        ssToast('Volume attached', 'ok');
        loadVolumes();
        if (selectedVol) loadVolumeDetail(selectedVol.id);
    });
}

function doDetach() {
    if (!selectedVol) return;
    if (!confirm('Detach volume "' + selectedVol.name + '" from instance ' + (selectedVol.instance_id || selectedVol.instance_name || '') + '?')) return;
    volPost('detach', { id: selectedVol.id }).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        ssToast('Volume detached', 'ok');
        loadVolumes();
        if (selectedVol) loadVolumeDetail(selectedVol.id);
    });
}

function doResize() {
    if (!selectedVol) return;
    var newSize = parseInt(document.getElementById('resize-size').value);
    if (!newSize || newSize <= parseInt(selectedVol.size_gb)) {
        ssToast('New size must be larger than ' + selectedVol.size_gb + ' GB', 'error'); return;
    }
    volPost('resize', { id: selectedVol.id, size_gb: newSize }).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        closeModal('modal-resize');
        ssToast('Volume resized to ' + newSize + ' GB', 'ok');
        loadVolumes();
        if (selectedVol) loadVolumeDetail(selectedVol.id);
    });
}

function doEncrypt() {
    if (!selectedVol) return;
    if (!confirm('Encrypt volume "' + selectedVol.name + '"? A key reference will be stored in Vault.')) return;
    volPost('encrypt', { id: selectedVol.id }).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        ssToast('Volume encrypted. Key at: ' + (d.vault_path || ''), 'ok');
        loadVolumes();
        loadVolumeDetail(selectedVol.id);
    });
}

// ── Init ──
loadVolumes();
</script>

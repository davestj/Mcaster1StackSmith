<?php
$page_id = 'networking'; $page_title = 'MC1 ElasticRoutes';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">
<link rel="stylesheet" href="/app/css/mc1-cloud.css">

<div class="page-header">
    <h1>MC1 ElasticRoutes</h1>
    <p>VLAN networking and IP pool management across all virtual networks</p>
</div>

<!-- Stats -->
<div class="grid-4" style="margin-bottom:1.5rem">
    <div class="stat-card"><div class="stat-value" id="stat-vnets">-</div><div class="stat-label">VNets</div></div>
    <div class="stat-card"><div class="stat-value" id="stat-allocated">-</div><div class="stat-label">Allocated IPs</div></div>
    <div class="stat-card"><div class="stat-value" id="stat-available">-</div><div class="stat-label">Available IPs</div></div>
    <div class="stat-card"><div class="stat-value" id="stat-vlans">-</div><div class="stat-label">VLANs</div></div>
</div>

<!-- Tabs -->
<div class="tabs">
    <button class="tab active" onclick="showTab('vnets')">VNets</button>
    <button class="tab" onclick="showTab('allocations')">IP Allocations</button>
</div>

<!-- ===== VNets Tab ===== -->
<div class="er-tab active" id="ertab-vnets">
    <div class="ec2-action-bar">
        <div class="ec2-action-left">
            <button class="ec2-btn ec2-btn-primary" onclick="openCreateVnetModal()">
                <svg class="si-btn" viewBox="0 0 16 16"><line x1="8" y1="3" x2="8" y2="13" stroke="#fff" stroke-width="2" stroke-linecap="round"/><line x1="3" y1="8" x2="13" y2="8" stroke="#fff" stroke-width="2" stroke-linecap="round"/></svg>
                Create VNet
            </button>
            <button class="ec2-btn ec2-btn-sm" onclick="loadVnets()">Refresh</button>
        </div>
        <div class="ec2-action-right">
            <input type="text" class="ec2-filter-input" id="vnet-filter" placeholder="Filter VNets..." oninput="filterVnets()" style="width:220px">
        </div>
    </div>
    <div id="vnet-cards"><p class="ec2-loading">Loading VNets...</p></div>
    <div id="vnet-detail" style="display:none"></div>
</div>

<!-- ===== IP Allocations Tab ===== -->
<div class="er-tab" id="ertab-allocations">
    <div class="ec2-action-bar">
        <div class="ec2-action-left">
            <button class="ec2-btn ec2-btn-primary" onclick="openAllocateModal()">
                <svg class="si-btn" viewBox="0 0 16 16"><line x1="8" y1="3" x2="8" y2="13" stroke="#fff" stroke-width="2" stroke-linecap="round"/><line x1="3" y1="8" x2="13" y2="8" stroke="#fff" stroke-width="2" stroke-linecap="round"/></svg>
                Allocate IP
            </button>
            <button class="ec2-btn ec2-btn-sm" onclick="loadAllocations()">Refresh</button>
        </div>
        <div class="ec2-action-right">
            <input type="text" class="ec2-filter-input" id="alloc-filter" placeholder="Filter allocations..." oninput="filterAllocations()" style="width:220px">
        </div>
    </div>
    <div class="ec2-grid-container" style="margin-top:.5rem">
        <div id="alloc-table"><p class="ec2-loading">Loading allocations...</p></div>
    </div>
</div>

<!-- ===== Create / Edit VNet Modal ===== -->
<div id="modal-vnet" class="ss-modal" style="display:none" onclick="if(event.target===this)closeVnetModal()">
    <div class="ss-modal-content" style="max-width:560px">
        <div class="ss-modal-header">
            <h2 id="modal-vnet-title">Create VNet</h2>
            <button class="ss-modal-close" onclick="closeVnetModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <input type="hidden" id="vnet-edit-id" value="">
            <div class="ec2-form-row">
                <label>Name <span style="color:var(--red)">*</span></label>
                <input type="text" class="ec2-input" id="vnet-name" placeholder="vnet-my-network">
            </div>
            <div class="ec2-form-row">
                <label>CIDR <span style="color:var(--red)">*</span></label>
                <input type="text" class="ec2-input" id="vnet-cidr" placeholder="10.3.3.0/24">
            </div>
            <div class="ec2-form-row-3">
                <div>
                    <label>VLAN ID</label>
                    <input type="text" class="ec2-input" id="vnet-vlan" placeholder="None">
                </div>
                <div>
                    <label>Gateway</label>
                    <input type="text" class="ec2-input" id="vnet-gateway" placeholder="10.3.3.1">
                </div>
                <div>
                    <label>Bridge Name</label>
                    <input type="text" class="ec2-input" id="vnet-bridge" placeholder="br0">
                </div>
            </div>
            <div class="ec2-form-row">
                <label>DNS Servers</label>
                <input type="text" class="ec2-input" id="vnet-dns" placeholder="10.3.3.179" value="10.3.3.179">
            </div>
            <div class="ec2-form-row">
                <label>Description</label>
                <input type="text" class="ec2-input" id="vnet-desc" placeholder="Short description">
            </div>
            <div class="ec2-form-row-3">
                <div>
                    <label>DHCP Enabled</label>
                    <select class="ec2-input" id="vnet-dhcp">
                        <option value="1">Yes</option>
                        <option value="0">No</option>
                    </select>
                </div>
                <div>
                    <label>DHCP Range Start</label>
                    <input type="text" class="ec2-input" id="vnet-dhcp-start" placeholder="10.3.3.100">
                </div>
                <div>
                    <label>DHCP Range End</label>
                    <input type="text" class="ec2-input" id="vnet-dhcp-end" placeholder="10.3.3.200">
                </div>
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn ec2-btn-primary" id="btn-save-vnet" onclick="saveVnet()">Create VNet</button>
                <button class="ec2-btn" onclick="closeVnetModal()">Cancel</button>
                <span id="modal-vnet-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </div>
    </div>
</div>

<!-- ===== Allocate IP Modal ===== -->
<div id="modal-allocate" class="ss-modal" style="display:none" onclick="if(event.target===this)closeAllocateModal()">
    <div class="ss-modal-content" style="max-width:520px">
        <div class="ss-modal-header">
            <h2>Allocate IP Address</h2>
            <button class="ss-modal-close" onclick="closeAllocateModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <div class="ec2-form-row">
                <label>VNet <span style="color:var(--red)">*</span></label>
                <select class="ec2-input" id="alloc-vnet" onchange="loadAvailableIPs()">
                    <option value="">-- Select VNet --</option>
                </select>
            </div>
            <div class="ec2-form-row">
                <label>IP Address <span style="color:var(--red)">*</span></label>
                <input type="text" class="ec2-input" id="alloc-ip" placeholder="10.3.3.10">
                <div id="available-ips-helper" style="margin-top:.35rem;font-size:.72rem;color:var(--text-light)"></div>
            </div>
            <div class="ec2-form-row-3">
                <div>
                    <label>Type</label>
                    <select class="ec2-input" id="alloc-type">
                        <option value="static">Static</option>
                        <option value="dhcp">DHCP</option>
                        <option value="reserved">Reserved</option>
                    </select>
                </div>
                <div>
                    <label>Assign To</label>
                    <input type="text" class="ec2-input" id="alloc-assigned" placeholder="mc1desktop">
                </div>
                <div>
                    <label>Hostname</label>
                    <input type="text" class="ec2-input" id="alloc-hostname" placeholder="mc1desktop.local">
                </div>
            </div>
            <div class="ec2-form-row">
                <label>MAC Address</label>
                <input type="text" class="ec2-input" id="alloc-mac" placeholder="AA:BB:CC:DD:EE:FF">
            </div>
            <div class="ec2-form-row">
                <label>Notes</label>
                <input type="text" class="ec2-input" id="alloc-notes" placeholder="Optional notes">
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn ec2-btn-primary" onclick="saveAllocation()">Allocate IP</button>
                <button class="ec2-btn" onclick="closeAllocateModal()">Cancel</button>
                <span id="modal-alloc-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </div>
    </div>
</div>

<style>
.er-tab { display:none; }
.er-tab.active { display:block; }

/* VNet Cards Grid */
.vnet-cards-grid {
    display:grid; grid-template-columns:repeat(auto-fill, minmax(380px, 1fr)); gap:.75rem;
}

/* VNet Card */
.vnet-card {
    background:var(--bg-white); border:1px solid var(--border-light); border-radius:8px;
    overflow:hidden; cursor:pointer; transition:box-shadow .15s, border-color .15s;
}
.vnet-card:hover { box-shadow:0 4px 16px rgba(0,0,0,.08); border-color:var(--border-medium); }
.vnet-card-header {
    display:flex; justify-content:space-between; align-items:flex-start; padding:.85rem 1rem .5rem;
}
.vnet-card-name { font-size:.92rem; font-weight:700; color:var(--text-primary); margin:0; }
.vnet-card-cidr { font-family:var(--mono); font-size:.78rem; color:var(--text-secondary); margin:.15rem 0 0; }
.vnet-card-body { padding:0 1rem .75rem; }
.vnet-card-meta { display:flex; gap:.5rem; align-items:center; flex-wrap:wrap; margin-bottom:.6rem; }
.vnet-card-details {
    display:grid; grid-template-columns:1fr 1fr; gap:.25rem .75rem; font-size:.78rem; color:var(--text-secondary);
}
.vnet-card-details dt { font-weight:600; color:var(--text-light); font-size:.7rem; text-transform:uppercase; letter-spacing:.04em; }
.vnet-card-details dd { margin:0 0 .25rem; }
.vnet-card-actions { display:flex; gap:.3rem; flex-shrink:0; }

/* VLAN Badges */
.vlan-badge {
    display:inline-flex; align-items:center; padding:2px 8px; border-radius:10px;
    font-size:.7rem; font-weight:600;
}
.vlan-none { background:var(--bg-tertiary); color:var(--text-light); }
.vlan-2 { background:rgba(59,130,246,.1); color:#2563eb; }
.vlan-4 { background:rgba(139,92,246,.1); color:#7c3aed; }
.vlan-other { background:rgba(6,182,212,.1); color:#0891b2; }

/* Status Badge */
.vnet-status {
    display:inline-flex; align-items:center; padding:2px 8px; border-radius:10px;
    font-size:.7rem; font-weight:600;
}
.vnet-status-active { background:rgba(34,197,94,.1); color:#16a34a; }
.vnet-status-inactive { background:rgba(156,163,175,.15); color:#6b7280; }

/* Subnet Usage Bar */
.subnet-bar-wrap {
    margin-top:.5rem; background:var(--bg-tertiary); border-radius:4px; height:8px; overflow:hidden;
    position:relative;
}
.subnet-bar-fill {
    height:100%; border-radius:4px; transition:width .3s ease;
}
.subnet-bar-label {
    font-size:.68rem; color:var(--text-light); margin-top:.2rem; text-align:right;
}
.bar-low { background:#22c55e; }
.bar-moderate { background:#f59e0b; }
.bar-high { background:#ef4444; }

/* Allocation Type Badges */
.alloc-type {
    display:inline-flex; align-items:center; padding:2px 8px; border-radius:10px;
    font-size:.68rem; font-weight:600;
}
.alloc-type-static { background:rgba(59,130,246,.1); color:#2563eb; }
.alloc-type-dhcp { background:rgba(34,197,94,.1); color:#16a34a; }
.alloc-type-reserved { background:rgba(245,158,11,.1); color:#d97706; }

/* Available IPs helper chips */
.avail-ip-chip {
    display:inline-block; padding:1px 6px; border-radius:3px; font-size:.7rem;
    font-family:var(--mono); background:var(--bg-tertiary); color:var(--text-secondary);
    cursor:pointer; margin:2px 2px 2px 0; transition:background .1s;
}
.avail-ip-chip:hover { background:rgba(59,130,246,.15); color:#2563eb; }

/* VNet detail expanded panel */
.vnet-detail-panel {
    border:1px solid var(--border-light); border-radius:8px; background:var(--bg-white);
    margin-top:1rem; overflow:hidden;
}
.vnet-detail-header {
    display:flex; justify-content:space-between; align-items:center;
    padding:.75rem 1rem; border-bottom:1px solid var(--border-light); background:var(--bg-tertiary);
}
.vnet-detail-header h3 { margin:0; font-size:.95rem; }
.vnet-detail-body { padding:1rem; }
</style>

<script src="/app/js/vms-icons.js"></script>
<script>
var ER_API = '/api/elastic-routes/v1/index.php';
var allVnets = [];
var allAllocations = [];
var expandedVnetId = null;

// ── Helpers ──
function erFetch(action, params) {
    var url = ER_API + '?action=' + action;
    if (params) Object.keys(params).forEach(function(k) {
        url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
    });
    return fetch(url, {credentials:'same-origin'}).then(function(r) { return r.json(); });
}

function erPost(action, body) {
    var fd = new URLSearchParams();
    Object.keys(body).forEach(function(k) { if (body[k] !== undefined && body[k] !== null) fd.append(k, body[k]); });
    return fetch(ER_API + '?action=' + action, {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: fd.toString(),
        credentials: 'same-origin'
    }).then(function(r) { return r.json(); });
}

function esc(s) {
    var d = document.createElement('div');
    d.textContent = s || '';
    return d.innerHTML;
}

// ── Tabs ──
function showTab(id) {
    document.querySelectorAll('.er-tab').forEach(function(t) { t.classList.remove('active'); });
    document.querySelectorAll('.tab').forEach(function(t) { t.classList.remove('active'); });
    document.getElementById('ertab-' + id).classList.add('active');
    event.target.classList.add('active');
}

// ── Subnet math ──
function cidrToTotal(cidr) {
    var parts = cidr.split('/');
    var mask = parseInt(parts[1]) || 24;
    return Math.pow(2, 32 - mask) - 2; // usable hosts
}

function usagePercent(allocated, total) {
    if (total <= 0) return 0;
    return Math.round((allocated / total) * 100);
}

function usageBarClass(pct) {
    if (pct > 85) return 'bar-high';
    if (pct > 50) return 'bar-moderate';
    return 'bar-low';
}

function vlanBadge(vlanId) {
    if (!vlanId || vlanId === '0' || vlanId === 0) return '<span class="vlan-badge vlan-none">No VLAN</span>';
    var cls = 'vlan-other';
    if (vlanId == 2) cls = 'vlan-2';
    else if (vlanId == 4) cls = 'vlan-4';
    return '<span class="vlan-badge ' + cls + '">VLAN ' + esc('' + vlanId) + '</span>';
}

function statusBadge(status) {
    var s = (status || 'active').toLowerCase();
    var cls = s === 'active' ? 'vnet-status-active' : 'vnet-status-inactive';
    return '<span class="vnet-status ' + cls + '">' + esc(s) + '</span>';
}

function allocTypeBadge(type) {
    var t = (type || 'static').toLowerCase();
    return '<span class="alloc-type alloc-type-' + esc(t) + '">' + esc(t) + '</span>';
}

// ── Load VNets ──
function loadVnets() {
    document.getElementById('vnet-cards').innerHTML = '<p class="ec2-loading">Loading VNets...</p>';
    document.getElementById('vnet-detail').style.display = 'none';
    expandedVnetId = null;

    erFetch('vnets').then(function(d) {
        if (!d || !d.vnets) {
            document.getElementById('vnet-cards').innerHTML = '<p class="ec2-empty">Failed to load VNets.</p>';
            return;
        }
        allVnets = d.vnets;
        renderVnets(allVnets);
        updateStats();
    }).catch(function() {
        document.getElementById('vnet-cards').innerHTML = '<p class="ec2-empty">Error connecting to API.</p>';
    });
}

function renderVnets(vnets) {
    if (!vnets.length) {
        document.getElementById('vnet-cards').innerHTML = '<div class="ec2-empty">No VNets configured. Click <strong>Create VNet</strong> to get started.</div>';
        return;
    }

    var html = '<div class="vnet-cards-grid">';
    vnets.forEach(function(v) {
        var totalHosts = cidrToTotal(v.cidr || '0.0.0.0/24');
        var allocCount = parseInt(v.allocated_ips) || 0;
        var pct = usagePercent(allocCount, totalHosts);
        var barCls = usageBarClass(pct);
        var dhcpRange = '';
        if (v.dhcp_enabled == 1 && v.dhcp_start && v.dhcp_end) {
            dhcpRange = esc(v.dhcp_start) + ' - ' + esc(v.dhcp_end);
        }

        html += '<div class="vnet-card" onclick="toggleVnetDetail(' + v.id + ')" data-name="' + esc(v.name) + '">';

        // Header
        html += '<div class="vnet-card-header">'
            + '<div>'
            +   '<p class="vnet-card-name">' + esc(v.name) + '</p>'
            +   '<p class="vnet-card-cidr">' + esc(v.cidr) + '</p>'
            + '</div>'
            + '<div class="vnet-card-actions" onclick="event.stopPropagation()">'
            +   '<button class="ec2-btn ec2-btn-sm" onclick="openEditVnetModal(' + v.id + ')" title="Edit">Edit</button>'
            +   '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteVnet(' + v.id + ',\'' + esc(v.name).replace(/'/g, "\\'") + '\')" title="Delete">Delete</button>'
            + '</div>'
            + '</div>';

        // Body
        html += '<div class="vnet-card-body">';

        // Badges
        html += '<div class="vnet-card-meta">'
            + vlanBadge(v.vlan_id)
            + statusBadge(v.status)
            + '</div>';

        // Details grid
        html += '<dl class="vnet-card-details">';
        html += '<dt>Gateway</dt><dd><code>' + esc(v.gateway || '--') + '</code></dd>';
        html += '<dt>DNS</dt><dd>' + esc(v.dns_servers || '--') + '</dd>';
        if (v.bridge_name) {
            html += '<dt>Bridge</dt><dd><code>' + esc(v.bridge_name) + '</code></dd>';
        }
        if (dhcpRange) {
            html += '<dt>DHCP Range</dt><dd>' + dhcpRange + '</dd>';
        }
        html += '</dl>';

        // Subnet usage bar
        html += '<div class="subnet-bar-wrap"><div class="subnet-bar-fill ' + barCls + '" style="width:' + Math.max(pct, 1) + '%"></div></div>';
        html += '<div class="subnet-bar-label">' + allocCount + ' / ' + totalHosts + ' IPs allocated (' + pct + '%)</div>';

        html += '</div>'; // card-body
        html += '</div>'; // vnet-card
    });
    html += '</div>';
    document.getElementById('vnet-cards').innerHTML = html;
}

function updateStats() {
    document.getElementById('stat-vnets').textContent = allVnets.length;
    var totalAlloc = 0;
    var totalAvail = 0;
    var vlanSet = {};
    allVnets.forEach(function(v) {
        var a = parseInt(v.allocated_ips) || 0;
        var t = cidrToTotal(v.cidr || '0.0.0.0/24');
        totalAlloc += a;
        totalAvail += (t - a);
        if (v.vlan_id && v.vlan_id !== '0' && v.vlan_id !== 0) vlanSet[v.vlan_id] = true;
    });
    document.getElementById('stat-allocated').textContent = totalAlloc;
    document.getElementById('stat-available').textContent = totalAvail;
    document.getElementById('stat-vlans').textContent = Object.keys(vlanSet).length;
}

// ── Filter VNets ──
function filterVnets() {
    var q = (document.getElementById('vnet-filter').value || '').toLowerCase();
    if (!q) { renderVnets(allVnets); return; }
    var filtered = allVnets.filter(function(v) {
        return (v.name || '').toLowerCase().indexOf(q) !== -1
            || (v.cidr || '').toLowerCase().indexOf(q) !== -1
            || (v.description || '').toLowerCase().indexOf(q) !== -1;
    });
    renderVnets(filtered);
}

// ── VNet Detail (expand) ──
function toggleVnetDetail(id) {
    if (expandedVnetId === id) {
        document.getElementById('vnet-detail').style.display = 'none';
        expandedVnetId = null;
        return;
    }
    expandedVnetId = id;
    var detail = document.getElementById('vnet-detail');
    detail.style.display = 'block';
    detail.innerHTML = '<p class="ec2-loading">Loading VNet details...</p>';

    erFetch('vnet', {id: id}).then(function(v) {
        if (!v || v.error) {
            detail.innerHTML = '<p class="ec2-empty">Failed to load VNet details.</p>';
            return;
        }
        renderVnetDetail(v);
    });
}

function renderVnetDetail(v) {
    var allocs = v.allocations || [];

    var html = '<div class="vnet-detail-panel">';

    // Header
    html += '<div class="vnet-detail-header">'
        + '<h3 style="display:flex;align-items:center;gap:.5rem">'
        + IC.network
        + esc(v.name) + ' <span style="font-weight:400;font-size:.82rem;color:var(--text-light)">(' + allocs.length + ' IP' + (allocs.length !== 1 ? 's' : '') + ' allocated)</span>'
        + '</h3>'
        + '<div style="display:flex;gap:.4rem">'
        + '<button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="openAllocateModalForVnet(' + v.id + ')">Allocate IP</button>'
        + '<button class="ec2-btn ec2-btn-sm" onclick="toggleVnetDetail(' + v.id + ')">Close</button>'
        + '</div></div>';

    // Allocations table
    html += '<div class="vnet-detail-body">';
    if (allocs.length) {
        html += '<table class="ec2-grid"><tr><th>IP Address</th><th>Type</th><th>Assigned To</th><th>Hostname</th><th>MAC</th><th>Notes</th><th></th></tr>';
        allocs.forEach(function(a) {
            html += '<tr>'
                + '<td class="ec2-mono"><strong>' + esc(a.ip_address) + '</strong></td>'
                + '<td>' + allocTypeBadge(a.allocation_type) + '</td>'
                + '<td>' + esc(a.assigned_to || '--') + '</td>'
                + '<td class="ec2-mono" style="font-size:.78rem">' + esc(a.hostname || '--') + '</td>'
                + '<td class="ec2-mono" style="font-size:.75rem">' + esc(a.mac_address || '--') + '</td>'
                + '<td style="font-size:.78rem;color:var(--text-light)">' + esc(a.notes || '') + '</td>'
                + '<td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="releaseIP(' + a.id + ',\'' + esc(a.ip_address) + '\')">Release</button></td>'
                + '</tr>';
        });
        html += '</table>';
    } else {
        html += '<p class="ec2-empty" style="padding:1.5rem">No IPs allocated in this VNet. Click <strong>Allocate IP</strong> to assign addresses.</p>';
    }

    html += '</div>'; // detail body
    html += '</div>'; // detail panel

    document.getElementById('vnet-detail').innerHTML = html;
}

// ── Load Allocations ──
function loadAllocations() {
    document.getElementById('alloc-table').innerHTML = '<p class="ec2-loading">Loading allocations...</p>';

    erFetch('allocations').then(function(d) {
        if (!d || !d.allocations) {
            document.getElementById('alloc-table').innerHTML = '<p class="ec2-empty">Failed to load allocations.</p>';
            return;
        }
        allAllocations = d.allocations;
        renderAllocations(allAllocations);
    }).catch(function() {
        document.getElementById('alloc-table').innerHTML = '<p class="ec2-empty">Error connecting to API.</p>';
    });
}

function renderAllocations(allocs) {
    if (!allocs.length) {
        document.getElementById('alloc-table').innerHTML = '<div class="ec2-empty">No IP allocations found. Click <strong>Allocate IP</strong> to assign addresses.</div>';
        return;
    }

    var html = '<table class="ec2-grid">'
        + '<tr><th>IP Address</th><th>VNet</th><th>Type</th><th>Assigned To</th><th>Hostname</th><th>MAC</th><th>Notes</th><th></th></tr>';

    allocs.forEach(function(a) {
        html += '<tr>'
            + '<td class="ec2-mono"><strong>' + esc(a.ip_address) + '</strong></td>'
            + '<td>' + esc(a.vnet_name) + ' <span style="font-size:.72rem;color:var(--text-light)">' + esc(a.vnet_cidr) + '</span></td>'
            + '<td>' + allocTypeBadge(a.allocation_type) + '</td>'
            + '<td>' + esc(a.assigned_to || '--') + '</td>'
            + '<td class="ec2-mono" style="font-size:.78rem">' + esc(a.hostname || '--') + '</td>'
            + '<td class="ec2-mono" style="font-size:.75rem">' + esc(a.mac_address || '--') + '</td>'
            + '<td style="font-size:.78rem;color:var(--text-light)">' + esc(a.notes || '') + '</td>'
            + '<td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="releaseIP(' + a.id + ',\'' + esc(a.ip_address) + '\')">Release</button></td>'
            + '</tr>';
    });

    html += '</table>';
    document.getElementById('alloc-table').innerHTML = html;
}

// ── Filter Allocations ──
function filterAllocations() {
    var q = (document.getElementById('alloc-filter').value || '').toLowerCase();
    if (!q) { renderAllocations(allAllocations); return; }
    var filtered = allAllocations.filter(function(a) {
        return (a.ip_address || '').toLowerCase().indexOf(q) !== -1
            || (a.vnet_name || '').toLowerCase().indexOf(q) !== -1
            || (a.assigned_to || '').toLowerCase().indexOf(q) !== -1
            || (a.hostname || '').toLowerCase().indexOf(q) !== -1
            || (a.allocation_type || '').toLowerCase().indexOf(q) !== -1
            || (a.notes || '').toLowerCase().indexOf(q) !== -1;
    });
    renderAllocations(filtered);
}

// ── Create / Edit VNet Modal ──
function openCreateVnetModal() {
    document.getElementById('modal-vnet-title').textContent = 'Create VNet';
    document.getElementById('btn-save-vnet').textContent = 'Create VNet';
    document.getElementById('vnet-edit-id').value = '';
    document.getElementById('vnet-name').value = '';
    document.getElementById('vnet-name').removeAttribute('readonly');
    document.getElementById('vnet-cidr').value = '';
    document.getElementById('vnet-vlan').value = '';
    document.getElementById('vnet-gateway').value = '';
    document.getElementById('vnet-bridge').value = '';
    document.getElementById('vnet-dns').value = '10.3.3.179';
    document.getElementById('vnet-desc').value = '';
    document.getElementById('vnet-dhcp').value = '1';
    document.getElementById('vnet-dhcp-start').value = '';
    document.getElementById('vnet-dhcp-end').value = '';
    document.getElementById('modal-vnet-msg').textContent = '';
    document.getElementById('modal-vnet').style.display = 'flex';
}

function openEditVnetModal(id) {
    var v = allVnets.find(function(x) { return x.id == id; });
    if (!v) return;

    document.getElementById('modal-vnet-title').textContent = 'Edit VNet';
    document.getElementById('btn-save-vnet').textContent = 'Save Changes';
    document.getElementById('vnet-edit-id').value = v.id;
    document.getElementById('vnet-name').value = v.name;
    document.getElementById('vnet-name').setAttribute('readonly', 'readonly');
    document.getElementById('vnet-cidr').value = v.cidr || '';
    document.getElementById('vnet-vlan').value = v.vlan_id || '';
    document.getElementById('vnet-gateway').value = v.gateway || '';
    document.getElementById('vnet-bridge').value = v.bridge_name || '';
    document.getElementById('vnet-dns').value = v.dns_servers || '';
    document.getElementById('vnet-desc').value = v.description || '';
    document.getElementById('vnet-dhcp').value = v.dhcp_enabled ? '1' : '0';
    document.getElementById('vnet-dhcp-start').value = v.dhcp_start || '';
    document.getElementById('vnet-dhcp-end').value = v.dhcp_end || '';
    document.getElementById('modal-vnet-msg').textContent = '';
    document.getElementById('modal-vnet').style.display = 'flex';
}

function closeVnetModal() {
    document.getElementById('modal-vnet').style.display = 'none';
}

function saveVnet() {
    var editId = document.getElementById('vnet-edit-id').value;
    var msgEl = document.getElementById('modal-vnet-msg');
    var name = document.getElementById('vnet-name').value.trim();
    var cidr = document.getElementById('vnet-cidr').value.trim();

    if (!name) { msgEl.textContent = 'Name is required.'; msgEl.style.color = 'var(--red)'; return; }
    if (!cidr) { msgEl.textContent = 'CIDR is required.'; msgEl.style.color = 'var(--red)'; return; }

    var body = {
        name: name,
        cidr: cidr,
        vlan_id: document.getElementById('vnet-vlan').value.trim(),
        gateway: document.getElementById('vnet-gateway').value.trim(),
        dns_servers: document.getElementById('vnet-dns').value.trim(),
        bridge_name: document.getElementById('vnet-bridge').value.trim(),
        description: document.getElementById('vnet-desc').value.trim(),
        dhcp_enabled: document.getElementById('vnet-dhcp').value,
        dhcp_start: document.getElementById('vnet-dhcp-start').value.trim(),
        dhcp_end: document.getElementById('vnet-dhcp-end').value.trim()
    };

    if (editId) {
        body.id = editId;
        erPost('update-vnet', body).then(function(r) {
            if (r && r.ok) {
                closeVnetModal();
                loadVnets();
            } else {
                msgEl.textContent = (r && r.error) || 'Update failed.';
                msgEl.style.color = 'var(--red)';
            }
        });
    } else {
        erPost('create-vnet', body).then(function(r) {
            if (r && r.ok) {
                closeVnetModal();
                loadVnets();
            } else {
                msgEl.textContent = (r && r.error) || 'Create failed.';
                msgEl.style.color = 'var(--red)';
            }
        });
    }
}

// ── Delete VNet ──
function deleteVnet(id, name) {
    if (!confirm('Delete VNet "' + name + '"? This will release all allocated IPs.')) return;
    erPost('delete-vnet', {id: id}).then(function(r) {
        if (r && r.ok) {
            if (expandedVnetId === id) {
                document.getElementById('vnet-detail').style.display = 'none';
                expandedVnetId = null;
            }
            loadVnets();
            loadAllocations();
        } else {
            alert((r && r.error) || 'Delete failed.');
        }
    });
}

// ── Allocate IP Modal ──
function openAllocateModal() {
    document.getElementById('alloc-vnet').innerHTML = '<option value="">-- Select VNet --</option>';
    allVnets.forEach(function(v) {
        document.getElementById('alloc-vnet').innerHTML += '<option value="' + v.id + '">' + esc(v.name) + ' (' + esc(v.cidr) + ')</option>';
    });
    document.getElementById('alloc-ip').value = '';
    document.getElementById('alloc-type').value = 'static';
    document.getElementById('alloc-assigned').value = '';
    document.getElementById('alloc-hostname').value = '';
    document.getElementById('alloc-mac').value = '';
    document.getElementById('alloc-notes').value = '';
    document.getElementById('available-ips-helper').innerHTML = '';
    document.getElementById('modal-alloc-msg').textContent = '';
    document.getElementById('modal-allocate').style.display = 'flex';
}

function openAllocateModalForVnet(vnetId) {
    openAllocateModal();
    document.getElementById('alloc-vnet').value = vnetId;
    loadAvailableIPs();
}

function closeAllocateModal() {
    document.getElementById('modal-allocate').style.display = 'none';
}

function loadAvailableIPs() {
    var vnetId = document.getElementById('alloc-vnet').value;
    var helper = document.getElementById('available-ips-helper');
    if (!vnetId) { helper.innerHTML = ''; return; }

    helper.innerHTML = '<span style="color:var(--text-light)">Loading available IPs...</span>';
    erFetch('available-ips', {vnet_id: vnetId}).then(function(d) {
        if (!d || !d.available || !d.available.length) {
            helper.innerHTML = '<span style="color:var(--text-light)">No available IPs found.</span>';
            return;
        }
        var chips = '';
        d.available.slice(0, 20).forEach(function(ip) {
            chips += '<span class="avail-ip-chip" onclick="document.getElementById(\'alloc-ip\').value=\'' + esc(ip) + '\'">' + esc(ip) + '</span>';
        });
        if (d.available.length > 20) {
            chips += '<span style="font-size:.7rem;color:var(--text-light);margin-left:.25rem">+ ' + (d.available.length - 20) + ' more</span>';
        }
        helper.innerHTML = '<div style="margin-top:.2rem"><strong style="font-size:.7rem;color:var(--text-secondary)">Available (click to select):</strong><br>' + chips + '</div>';
    });
}

function saveAllocation() {
    var vnetId = document.getElementById('alloc-vnet').value;
    var ip = document.getElementById('alloc-ip').value.trim();
    var msgEl = document.getElementById('modal-alloc-msg');

    if (!vnetId) { msgEl.textContent = 'Select a VNet.'; msgEl.style.color = 'var(--red)'; return; }
    if (!ip) { msgEl.textContent = 'IP address is required.'; msgEl.style.color = 'var(--red)'; return; }

    erPost('allocate', {
        vnet_id: vnetId,
        ip_address: ip,
        allocation_type: document.getElementById('alloc-type').value,
        assigned_to: document.getElementById('alloc-assigned').value.trim(),
        hostname: document.getElementById('alloc-hostname').value.trim(),
        mac_address: document.getElementById('alloc-mac').value.trim(),
        notes: document.getElementById('alloc-notes').value.trim()
    }).then(function(r) {
        if (r && r.ok) {
            closeAllocateModal();
            loadVnets();
            loadAllocations();
            if (expandedVnetId) {
                var eid = expandedVnetId;
                expandedVnetId = null;
                setTimeout(function() { toggleVnetDetail(eid); }, 300);
            }
        } else {
            msgEl.textContent = (r && r.error) || 'Allocation failed.';
            msgEl.style.color = 'var(--red)';
        }
    });
}

// ── Release IP ──
function releaseIP(id, ip) {
    if (!confirm('Release IP ' + ip + '?')) return;
    erPost('release', {id: id}).then(function(r) {
        if (r && r.ok) {
            loadVnets();
            loadAllocations();
            if (expandedVnetId) {
                var eid = expandedVnetId;
                expandedVnetId = null;
                setTimeout(function() { toggleVnetDetail(eid); }, 200);
            }
        } else {
            alert((r && r.error) || 'Release failed.');
        }
    });
}
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>loadVnets(); loadAllocations();</script>

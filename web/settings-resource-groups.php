<?php
$page_id = 'settings'; $page_title = 'Resource Groups';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">

<div class="page-header">
    <h1>Resource Groups</h1>
    <p>Azure-style resource organization — group hosts, VMs, clusters, and services.</p>
</div>

<!-- Action bar -->
<div class="ec2-action-bar">
    <div class="ec2-action-left">
        <button class="ec2-btn ec2-btn-primary" onclick="openCreateModal()">
            <svg class="si-btn" viewBox="0 0 16 16"><line x1="8" y1="3" x2="8" y2="13" stroke="#fff" stroke-width="2" stroke-linecap="round"/><line x1="3" y1="8" x2="13" y2="8" stroke="#fff" stroke-width="2" stroke-linecap="round"/></svg>
            Create Resource Group
        </button>
        <button class="ec2-btn ec2-btn-sm" onclick="loadGroups()">Refresh</button>
    </div>
    <div class="ec2-action-right">
        <input type="text" class="ec2-filter-input" id="rg-filter" placeholder="Filter groups..." oninput="filterGroups()" style="width:220px">
    </div>
</div>

<!-- Resource Group Cards -->
<div id="rg-cards"><p class="ec2-loading">Loading resource groups...</p></div>

<!-- Expanded Group Detail -->
<div id="rg-detail" style="display:none"></div>

<!-- Create / Edit Resource Group Modal -->
<div id="modal-create" class="ss-modal" style="display:none" onclick="if(event.target===this)closeCreateModal()">
    <div class="ss-modal-content" style="max-width:520px">
        <div class="ss-modal-header">
            <h2 id="modal-create-title">Create Resource Group</h2>
            <button class="ss-modal-close" onclick="closeCreateModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <input type="hidden" id="rg-edit-id" value="">
            <div class="ec2-form-row">
                <label>Name <span style="color:var(--red)">*</span></label>
                <input type="text" class="ec2-input" id="rg-name" placeholder="rg-my-group">
                <span style="font-size:.72rem;color:var(--text-light)">Convention: prefix with "rg-"</span>
            </div>
            <div class="ec2-form-row">
                <label>Description</label>
                <input type="text" class="ec2-input" id="rg-desc" placeholder="Short description of this resource group">
            </div>
            <div class="ec2-form-row">
                <label>Color</label>
                <div id="color-picker" style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
                    <span class="rg-color-swatch" data-color="#3b82f6" style="background:#3b82f6" onclick="pickColor(this)"></span>
                    <span class="rg-color-swatch" data-color="#22c55e" style="background:#22c55e" onclick="pickColor(this)"></span>
                    <span class="rg-color-swatch" data-color="#f59e0b" style="background:#f59e0b" onclick="pickColor(this)"></span>
                    <span class="rg-color-swatch" data-color="#8b5cf6" style="background:#8b5cf6" onclick="pickColor(this)"></span>
                    <span class="rg-color-swatch" data-color="#06b6d4" style="background:#06b6d4" onclick="pickColor(this)"></span>
                    <span class="rg-color-swatch" data-color="#ec4899" style="background:#ec4899" onclick="pickColor(this)"></span>
                    <input type="color" id="rg-color-custom" value="#3b82f6" onchange="pickCustomColor(this.value)" style="width:28px;height:28px;border:none;cursor:pointer;background:none;padding:0">
                    <input type="hidden" id="rg-color" value="#3b82f6">
                </div>
            </div>
            <div class="ec2-form-row">
                <label>Tags</label>
                <input type="text" class="ec2-input" id="rg-tags" placeholder="production, compute, kvm (comma-separated)">
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn ec2-btn-primary" id="btn-save-group" onclick="saveGroup()">Create Group</button>
                <button class="ec2-btn" onclick="closeCreateModal()">Cancel</button>
                <span id="modal-create-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </div>
    </div>
</div>

<!-- Add Member Modal -->
<div id="modal-member" class="ss-modal" style="display:none" onclick="if(event.target===this)closeMemberModal()">
    <div class="ss-modal-content" style="max-width:480px">
        <div class="ss-modal-header">
            <h2>Add Member</h2>
            <button class="ss-modal-close" onclick="closeMemberModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <input type="hidden" id="member-rg-id" value="">
            <div class="ec2-form-row">
                <label>Resource Type <span style="color:var(--red)">*</span></label>
                <select class="ec2-input" id="member-type">
                    <option value="host">Host</option>
                    <option value="vm">VM</option>
                    <option value="cluster">Cluster</option>
                    <option value="dns_server">DNS Server</option>
                    <option value="mail_server">Mail Server</option>
                    <option value="service">Service</option>
                </select>
            </div>
            <div class="ec2-form-row">
                <label>Resource ID <span style="color:var(--red)">*</span></label>
                <input type="text" class="ec2-input" id="member-res-id" placeholder="e.g. mc1desktop, mc1-kvm-1">
            </div>
            <div class="ec2-form-row">
                <label>Resource Name</label>
                <input type="text" class="ec2-input" id="member-res-name" placeholder="Display name (defaults to ID)">
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn ec2-btn-primary" onclick="addMember()">Add Member</button>
                <button class="ec2-btn" onclick="closeMemberModal()">Cancel</button>
                <span id="modal-member-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </div>
    </div>
</div>

<style>
.rg-color-swatch {
    display:inline-block; width:28px; height:28px; border-radius:6px; cursor:pointer;
    border:2px solid transparent; transition:border-color .15s, transform .1s;
}
.rg-color-swatch:hover { transform:scale(1.15); }
.rg-color-swatch.selected { border-color:var(--text-primary); box-shadow:0 0 0 2px rgba(0,0,0,.15); }

.rg-card {
    background:var(--bg-white); border:1px solid var(--border-light); border-radius:8px;
    display:flex; overflow:hidden; cursor:pointer; transition:box-shadow .15s, border-color .15s;
}
.rg-card:hover { box-shadow:0 4px 16px rgba(0,0,0,.08); border-color:var(--border-medium); }
.rg-card-accent { width:6px; flex-shrink:0; }
.rg-card-body { flex:1; padding:.85rem 1rem; min-width:0; }
.rg-card-top { display:flex; justify-content:space-between; align-items:flex-start; gap:.5rem; }
.rg-card-name { font-size:.92rem; font-weight:700; color:var(--text-primary); margin:0; }
.rg-card-desc { font-size:.78rem; color:var(--text-secondary); margin:.25rem 0 .5rem; }
.rg-card-meta { display:flex; gap:.6rem; align-items:center; flex-wrap:wrap; }
.rg-card-actions { display:flex; gap:.3rem; flex-shrink:0; }

.rg-badge {
    display:inline-flex; align-items:center; gap:.25rem; padding:2px 8px; border-radius:10px;
    font-size:.7rem; font-weight:600; background:var(--bg-tertiary); color:var(--text-secondary);
}
.rg-badge-count { background:rgba(59,130,246,.1); color:#3b82f6; }

.rg-tag {
    display:inline-block; padding:1px 6px; border-radius:3px; font-size:.65rem;
    font-weight:600; background:var(--bg-tertiary); color:var(--text-light); letter-spacing:.03em;
}

.rg-cards-grid {
    display:grid; grid-template-columns:repeat(auto-fill, minmax(360px, 1fr)); gap:.75rem;
}

.rg-type-badge {
    display:inline-flex; align-items:center; gap:.25rem; padding:2px 8px; border-radius:10px;
    font-size:.68rem; font-weight:600;
}
.rg-type-host { background:rgba(59,130,246,.1); color:#2563eb; }
.rg-type-vm { background:rgba(34,197,94,.1); color:#16a34a; }
.rg-type-cluster { background:rgba(139,92,246,.1); color:#7c3aed; }
.rg-type-dns_server { background:rgba(6,182,212,.1); color:#0891b2; }
.rg-type-mail_server { background:rgba(236,72,153,.1); color:#db2777; }
.rg-type-service { background:rgba(245,158,11,.1); color:#d97706; }

.rg-detail-panel {
    border:1px solid var(--border-light); border-radius:8px; background:var(--bg-white);
    margin-top:1rem; overflow:hidden;
}
.rg-detail-header {
    display:flex; justify-content:space-between; align-items:center;
    padding:.75rem 1rem; border-bottom:1px solid var(--border-light); background:var(--bg-tertiary);
}
.rg-detail-header h3 { margin:0; font-size:.95rem; }
.rg-detail-body { padding:1rem; }

.rg-config-row {
    display:flex; gap:.5rem; align-items:center; margin-bottom:.5rem;
}
.rg-config-row input { flex:1; }
</style>

<script src="/app/js/vms-icons.js"></script>
<script>
var RG_API = '/api/resource-groups/v1/index.php';
var allGroups = [];
var expandedGroupId = null;

// ── API Helpers ──
function rgApi(action, params) {
    var url = RG_API + '?action=' + action;
    if (params) Object.keys(params).forEach(function(k) {
        url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
    });
    return fetch(url, {credentials:'same-origin'}).then(function(r) { return r.json(); });
}

function rgPost(action, body) {
    var fd = new URLSearchParams();
    Object.keys(body).forEach(function(k) { fd.append(k, body[k]); });
    return fetch(RG_API + '?action=' + action, {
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

// ── Type Icons ──
var typeIcons = {
    host: IC.server,
    vm: IC.launch,
    cluster: IC.cloud,
    dns_server: IC.network,
    mail_server: IC.shield,
    service: IC.cpu
};

function typeIcon(t) {
    return typeIcons[t] || IC.server;
}

function typeLabel(t) {
    return (t || '').replace(/_/g, ' ');
}

// ── Load Groups ──
function loadGroups() {
    document.getElementById('rg-cards').innerHTML = '<p class="ec2-loading">Loading resource groups...</p>';
    document.getElementById('rg-detail').style.display = 'none';
    expandedGroupId = null;

    rgApi('list').then(function(d) {
        if (!d || !d.groups) {
            document.getElementById('rg-cards').innerHTML = '<p class="ec2-empty">Failed to load resource groups.</p>';
            return;
        }
        allGroups = d.groups;
        renderGroups(allGroups);
    }).catch(function() {
        document.getElementById('rg-cards').innerHTML = '<p class="ec2-empty">Error connecting to API.</p>';
    });
}

function renderGroups(groups) {
    if (!groups.length) {
        document.getElementById('rg-cards').innerHTML = '<div class="ec2-empty">No resource groups yet. Click <strong>Create Resource Group</strong> to get started.</div>';
        return;
    }

    var html = '<div class="rg-cards-grid">';
    groups.forEach(function(g) {
        var tags = parseTags(g.tags);
        var tagHtml = '';
        if (tags.length) {
            tags.forEach(function(t) {
                tagHtml += '<span class="rg-tag">' + esc(t) + '</span> ';
            });
        }

        html += '<div class="rg-card" onclick="toggleDetail(' + g.id + ')" data-name="' + esc(g.name) + '">'
            + '<div class="rg-card-accent" style="background:' + esc(g.color || '#3b82f6') + '"></div>'
            + '<div class="rg-card-body">'
            +   '<div class="rg-card-top">'
            +     '<div>'
            +       '<p class="rg-card-name">' + esc(g.name) + '</p>'
            +       '<p class="rg-card-desc">' + esc(g.description || 'No description') + '</p>'
            +     '</div>'
            +     '<div class="rg-card-actions" onclick="event.stopPropagation()">'
            +       '<button class="ec2-btn ec2-btn-sm" onclick="openEditModal(' + g.id + ')" title="Edit">Edit</button>'
            +       '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteGroup(' + g.id + ',\'' + esc(g.name).replace(/'/g, "\\'") + '\')" title="Delete">Delete</button>'
            +     '</div>'
            +   '</div>'
            +   '<div class="rg-card-meta">'
            +     '<span class="rg-badge rg-badge-count">' + (g.member_count || 0) + ' member' + ((g.member_count || 0) !== 1 ? 's' : '') + '</span>'
            +     tagHtml
            +   '</div>'
            + '</div>'
            + '</div>';
    });
    html += '</div>';
    document.getElementById('rg-cards').innerHTML = html;
}

function parseTags(tags) {
    if (!tags) return [];
    if (Array.isArray(tags)) return tags;
    try {
        var parsed = JSON.parse(tags);
        if (Array.isArray(parsed)) return parsed;
        if (typeof parsed === 'string') return parsed.split(',').map(function(t) { return t.trim(); }).filter(Boolean);
    } catch(e) {}
    if (typeof tags === 'string') return tags.split(',').map(function(t) { return t.trim(); }).filter(Boolean);
    return [];
}

// ── Filter ──
function filterGroups() {
    var q = (document.getElementById('rg-filter').value || '').toLowerCase();
    if (!q) { renderGroups(allGroups); return; }
    var filtered = allGroups.filter(function(g) {
        return (g.name || '').toLowerCase().indexOf(q) !== -1
            || (g.description || '').toLowerCase().indexOf(q) !== -1
            || (g.tags || '').toLowerCase().indexOf(q) !== -1;
    });
    renderGroups(filtered);
}

// ── Group Detail (expand) ──
function toggleDetail(id) {
    if (expandedGroupId === id) {
        document.getElementById('rg-detail').style.display = 'none';
        expandedGroupId = null;
        return;
    }
    expandedGroupId = id;
    var detail = document.getElementById('rg-detail');
    detail.style.display = 'block';
    detail.innerHTML = '<p class="ec2-loading">Loading group details...</p>';

    rgApi('get', {id: id}).then(function(g) {
        if (!g || g.error) {
            detail.innerHTML = '<p class="ec2-empty">Failed to load group details.</p>';
            return;
        }
        renderDetail(g);
    });
}

function renderDetail(g) {
    var members = g.members || [];
    var config = g.config || {};
    var configKeys = Object.keys(config);

    var html = '<div class="rg-detail-panel">';

    // Header
    html += '<div class="rg-detail-header">'
        + '<h3 style="display:flex;align-items:center;gap:.5rem">'
        + '<span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:' + esc(g.color || '#3b82f6') + '"></span>'
        + esc(g.name) + ' <span style="font-weight:400;font-size:.82rem;color:var(--text-light)">(' + members.length + ' member' + (members.length !== 1 ? 's' : '') + ')</span>'
        + '</h3>'
        + '<div style="display:flex;gap:.4rem">'
        + '<button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="openMemberModal(' + g.id + ')">Add Member</button>'
        + '<button class="ec2-btn ec2-btn-sm" onclick="toggleDetail(' + g.id + ')">Close</button>'
        + '</div></div>';

    // Members table
    html += '<div class="rg-detail-body">';
    if (members.length) {
        html += '<table class="ec2-grid"><tr><th>Type</th><th>Name</th><th>Resource ID</th><th>Added</th><th></th></tr>';
        members.forEach(function(m) {
            html += '<tr>'
                + '<td><span class="rg-type-badge rg-type-' + esc(m.resource_type) + '">' + typeIcon(m.resource_type) + ' ' + esc(typeLabel(m.resource_type)) + '</span></td>'
                + '<td><strong>' + esc(m.resource_name) + '</strong></td>'
                + '<td class="ec2-mono" style="font-size:.78rem">' + esc(m.resource_id) + '</td>'
                + '<td style="font-size:.78rem;color:var(--text-light)">' + esc(formatDate(m.added_at)) + '</td>'
                + '<td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="removeMember(' + g.id + ',\'' + esc(m.resource_type) + '\',\'' + esc(m.resource_id).replace(/'/g, "\\'") + '\')">Remove</button></td>'
                + '</tr>';
        });
        html += '</table>';
    } else {
        html += '<p class="ec2-empty" style="padding:1.5rem">No members in this group. Click <strong>Add Member</strong> to assign resources.</p>';
    }

    // Agent Config Section
    html += '<div style="margin-top:1.25rem;border-top:1px solid var(--border-light);padding-top:1rem">'
        + '<h4 style="font-size:.88rem;margin:0 0 .75rem;display:flex;align-items:center;gap:.5rem">'
        + IC.cpu + ' Agent Configuration</h4>';

    if (configKeys.length) {
        configKeys.forEach(function(k) {
            html += '<div class="rg-config-row">'
                + '<input type="text" class="ec2-input" value="' + esc(k) + '" readonly style="flex:.4;background:var(--bg-tertiary)">'
                + '<input type="text" class="ec2-input" value="' + esc(config[k]) + '" readonly style="flex:.6">'
                + '<button class="ec2-btn ec2-btn-sm" onclick="editConfig(\'' + esc(g.name) + '\',\'' + esc(k) + '\',\'' + esc(config[k]).replace(/'/g, "\\'") + '\')">Edit</button>'
                + '</div>';
        });
    } else {
        html += '<p style="font-size:.82rem;color:var(--text-light);margin:0 0 .5rem">No agent configs set for this group.</p>';
    }

    // Add config row
    html += '<div class="rg-config-row" style="margin-top:.5rem">'
        + '<input type="text" class="ec2-input" id="cfg-key-' + g.id + '" placeholder="Config key (e.g. poll_interval)" style="flex:.4">'
        + '<input type="text" class="ec2-input" id="cfg-val-' + g.id + '" placeholder="Value" style="flex:.6">'
        + '<button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="saveConfig(\'' + esc(g.name) + '\',' + g.id + ')">Add</button>'
        + '</div>';

    // Default config suggestions
    html += '<div style="margin-top:.4rem;font-size:.7rem;color:var(--text-light)">'
        + 'Common keys: <code>poll_interval</code>, <code>features</code>, <code>roles</code>'
        + '</div>';

    html += '</div>'; // config section
    html += '</div>'; // detail body
    html += '</div>'; // detail panel

    document.getElementById('rg-detail').innerHTML = html;
}

function formatDate(d) {
    if (!d) return '-';
    try {
        var dt = new Date(d);
        return dt.toLocaleDateString('en-US', {year:'numeric', month:'short', day:'numeric'});
    } catch(e) { return d; }
}

// ── Create / Edit Modal ──
function openCreateModal() {
    document.getElementById('modal-create-title').textContent = 'Create Resource Group';
    document.getElementById('btn-save-group').textContent = 'Create Group';
    document.getElementById('rg-edit-id').value = '';
    document.getElementById('rg-name').value = '';
    document.getElementById('rg-desc').value = '';
    document.getElementById('rg-color').value = '#3b82f6';
    document.getElementById('rg-tags').value = '';
    document.getElementById('rg-name').removeAttribute('readonly');
    document.getElementById('modal-create-msg').textContent = '';
    selectColorSwatch('#3b82f6');
    document.getElementById('modal-create').style.display = 'flex';
}

function openEditModal(id) {
    var g = allGroups.find(function(x) { return x.id == id; });
    if (!g) return;

    document.getElementById('modal-create-title').textContent = 'Edit Resource Group';
    document.getElementById('btn-save-group').textContent = 'Save Changes';
    document.getElementById('rg-edit-id').value = g.id;
    document.getElementById('rg-name').value = g.name;
    document.getElementById('rg-name').setAttribute('readonly', 'readonly');
    document.getElementById('rg-desc').value = g.description || '';
    document.getElementById('rg-color').value = g.color || '#3b82f6';
    document.getElementById('rg-tags').value = parseTags(g.tags).join(', ');
    document.getElementById('modal-create-msg').textContent = '';
    selectColorSwatch(g.color || '#3b82f6');
    document.getElementById('modal-create').style.display = 'flex';
}

function closeCreateModal() {
    document.getElementById('modal-create').style.display = 'none';
}

function pickColor(el) {
    selectColorSwatch(el.getAttribute('data-color'));
}

function pickCustomColor(hex) {
    document.getElementById('rg-color').value = hex;
    var swatches = document.querySelectorAll('.rg-color-swatch');
    swatches.forEach(function(s) { s.classList.remove('selected'); });
}

function selectColorSwatch(color) {
    document.getElementById('rg-color').value = color;
    document.getElementById('rg-color-custom').value = color;
    var swatches = document.querySelectorAll('.rg-color-swatch');
    var found = false;
    swatches.forEach(function(s) {
        if (s.getAttribute('data-color') === color) {
            s.classList.add('selected');
            found = true;
        } else {
            s.classList.remove('selected');
        }
    });
    if (!found) {
        document.getElementById('rg-color-custom').value = color;
    }
}

function saveGroup() {
    var editId = document.getElementById('rg-edit-id').value;
    var name = document.getElementById('rg-name').value.trim();
    var desc = document.getElementById('rg-desc').value.trim();
    var color = document.getElementById('rg-color').value;
    var tags = document.getElementById('rg-tags').value.trim();
    var msgEl = document.getElementById('modal-create-msg');

    if (!name) { msgEl.textContent = 'Name is required.'; msgEl.style.color = 'var(--red)'; return; }

    if (editId) {
        // Update
        rgPost('update', {id: editId, name: name, description: desc, color: color}).then(function(r) {
            if (r && r.ok) {
                closeCreateModal();
                loadGroups();
            } else {
                msgEl.textContent = (r && r.error) || 'Update failed.';
                msgEl.style.color = 'var(--red)';
            }
        });
    } else {
        // Create
        var tagsArr = tags ? tags.split(',').map(function(t) { return t.trim(); }).filter(Boolean) : [];
        rgPost('create', {name: name, description: desc, color: color, tags: tagsArr.length ? JSON.stringify(tagsArr) : ''}).then(function(r) {
            if (r && r.ok) {
                closeCreateModal();
                loadGroups();
            } else {
                msgEl.textContent = (r && r.error) || 'Create failed.';
                msgEl.style.color = 'var(--red)';
            }
        });
    }
}

// ── Delete Group ──
function deleteGroup(id, name) {
    if (!confirm('Delete resource group "' + name + '"? This will remove all members and configs.')) return;
    rgPost('delete', {id: id}).then(function(r) {
        if (r && r.ok) {
            if (expandedGroupId === id) {
                document.getElementById('rg-detail').style.display = 'none';
                expandedGroupId = null;
            }
            loadGroups();
        } else {
            alert((r && r.error) || 'Delete failed.');
        }
    });
}

// ── Member Modal ──
function openMemberModal(rgId) {
    document.getElementById('member-rg-id').value = rgId;
    document.getElementById('member-type').value = 'host';
    document.getElementById('member-res-id').value = '';
    document.getElementById('member-res-name').value = '';
    document.getElementById('modal-member-msg').textContent = '';
    document.getElementById('modal-member').style.display = 'flex';
}

function closeMemberModal() {
    document.getElementById('modal-member').style.display = 'none';
}

function addMember() {
    var rgId = document.getElementById('member-rg-id').value;
    var type = document.getElementById('member-type').value;
    var resId = document.getElementById('member-res-id').value.trim();
    var resName = document.getElementById('member-res-name').value.trim() || resId;
    var msgEl = document.getElementById('modal-member-msg');

    if (!resId) { msgEl.textContent = 'Resource ID is required.'; msgEl.style.color = 'var(--red)'; return; }

    rgPost('add-member', {resource_group_id: rgId, resource_type: type, resource_id: resId, resource_name: resName}).then(function(r) {
        if (r && r.ok) {
            closeMemberModal();
            toggleDetail(expandedGroupId); // close
            expandedGroupId = null;
            loadGroups(); // refresh counts
            setTimeout(function() { toggleDetail(parseInt(rgId)); }, 300);
        } else {
            msgEl.textContent = (r && r.error) || 'Add member failed.';
            msgEl.style.color = 'var(--red)';
        }
    });
}

function removeMember(rgId, type, resId) {
    if (!confirm('Remove ' + type + ' "' + resId + '" from this group?')) return;
    rgPost('remove-member', {resource_group_id: rgId, resource_type: type, resource_id: resId}).then(function(r) {
        if (r && r.ok) {
            toggleDetail(expandedGroupId); // close
            expandedGroupId = null;
            loadGroups();
            setTimeout(function() { toggleDetail(rgId); }, 300);
        } else {
            alert((r && r.error) || 'Remove failed.');
        }
    });
}

// ── Agent Config ──
function saveConfig(groupName, groupId) {
    var key = document.getElementById('cfg-key-' + groupId).value.trim();
    var val = document.getElementById('cfg-val-' + groupId).value.trim();
    if (!key || !val) { alert('Both key and value are required.'); return; }

    rgPost('set-config', {target: groupName, target_type: 'resource_group', key: key, value: val}).then(function(r) {
        if (r && r.ok) {
            // Refresh detail
            toggleDetail(expandedGroupId);
            expandedGroupId = null;
            setTimeout(function() { toggleDetail(groupId); }, 200);
        } else {
            alert((r && r.error) || 'Save config failed.');
        }
    });
}

function editConfig(groupName, key, currentVal) {
    var newVal = prompt('Edit value for "' + key + '":', currentVal);
    if (newVal === null) return;
    rgPost('set-config', {target: groupName, target_type: 'resource_group', key: key, value: newVal}).then(function(r) {
        if (r && r.ok) {
            var gId = expandedGroupId;
            toggleDetail(expandedGroupId);
            expandedGroupId = null;
            setTimeout(function() { toggleDetail(gId); }, 200);
        } else {
            alert((r && r.error) || 'Update config failed.');
        }
    });
}
</script>

<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>loadGroups();</script>

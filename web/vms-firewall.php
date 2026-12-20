<?php
$page_id = 'vms'; $page_title = 'Security Groups';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>

<!-- ===== MAIN CONTENT ===== -->
<main class="ec2-main">

<!-- ==================== SECURITY GROUPS LIST ==================== -->
<div id="view-list">
    <div class="ec2-topbar">
        <h1 class="ec2-title"><svg class="si-title" viewBox="0 0 24 24"><path d="M12 2L4 6v6c0 5.5 3.4 10.7 8 12 4.6-1.3 8-6.5 8-12V6l-8-4z" fill="url(#gShieldT)"/><path d="M9 12l2 2 4-4" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><defs><linearGradient id="gShieldT" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#10b981"/><stop offset="1" stop-color="#047857"/></linearGradient></defs></svg>Security Groups <span class="ec2-count" id="sg-count">(0)</span></h1>
    </div>

    <div class="ec2-action-bar">
        <div class="ec2-action-left">
            <button class="ec2-btn ec2-btn-primary" onclick="showCreateModal()">Create security group</button>
            <button class="ec2-btn" id="btn-delete-sg" disabled onclick="deleteSg()">Delete</button>
        </div>
        <div class="ec2-action-right">
            <button class="ec2-btn ec2-btn-sm" onclick="loadGroups()">Refresh</button>
        </div>
    </div>

    <div class="ec2-filter-bar">
        <input class="ec2-filter-input" id="sg-filter" placeholder="Filter security groups..." oninput="filterGroups()">
    </div>

    <div class="ec2-grid-container">
        <div id="sg-table"><p class="ec2-loading">Loading security groups...</p></div>
    </div>

    <!-- Detail Panel -->
    <div class="ec2-detail-panel" id="sg-detail-panel" style="display:none">
        <div class="ec2-detail-header" onclick="toggleDetail()">
            <span id="sg-detail-title">Security Group Details</span>
            <span id="sg-detail-toggle">&#9660;</span>
        </div>
        <div class="ec2-detail-body" id="sg-detail-body"></div>
    </div>
</div>

<!-- ==================== CREATE MODAL ==================== -->
<div class="ss-modal" id="modal-create" style="display:none">
    <div class="ss-modal-content" style="max-width:520px">
        <div class="ss-modal-header">
            <h2>Create Security Group</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-create')">&times;</button>
        </div>
        <div class="ec2-form-row">
            <label>Security group name</label>
            <input class="ec2-input" id="create-name" placeholder="e.g. web-servers">
        </div>
        <div class="ec2-form-row">
            <label>Description</label>
            <input class="ec2-input" id="create-desc" placeholder="Allow HTTP/HTTPS traffic">
        </div>
        <div class="ec2-form-actions">
            <button class="ec2-btn ec2-btn-primary" onclick="doCreate()">Create</button>
            <button class="ec2-btn" onclick="closeModal('modal-create')">Cancel</button>
        </div>
    </div>
</div>

<!-- ==================== ADD RULE MODAL ==================== -->
<div class="ss-modal" id="modal-rule" style="display:none">
    <div class="ss-modal-content" style="max-width:620px">
        <div class="ss-modal-header">
            <h2>Add Rule</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-rule')">&times;</button>
        </div>
        <div class="ec2-form-row">
            <label>Direction</label>
            <select class="ec2-input" id="rule-direction">
                <option value="inbound">Inbound</option>
                <option value="outbound">Outbound</option>
            </select>
        </div>
        <div class="ec2-form-row-3">
            <div>
                <label>Protocol</label>
                <select class="ec2-input" id="rule-protocol" onchange="onProtocolChange()">
                    <option value="tcp">TCP</option>
                    <option value="udp">UDP</option>
                    <option value="icmp">ICMP</option>
                    <option value="all">All Traffic</option>
                </select>
            </div>
            <div>
                <label>Port from</label>
                <input class="ec2-input" id="rule-port-from" type="number" placeholder="80" min="0" max="65535">
            </div>
            <div>
                <label>Port to</label>
                <input class="ec2-input" id="rule-port-to" type="number" placeholder="80" min="0" max="65535">
            </div>
        </div>
        <div class="ec2-form-row">
            <label>Source / CIDR</label>
            <input class="ec2-input" id="rule-cidr" placeholder="0.0.0.0/0" value="0.0.0.0/0">
        </div>
        <div class="ec2-form-row">
            <label>Description (optional)</label>
            <input class="ec2-input" id="rule-desc" placeholder="Allow SSH from office">
        </div>
        <div class="ec2-form-actions">
            <button class="ec2-btn ec2-btn-primary" onclick="doAddRule()">Add rule</button>
            <button class="ec2-btn" onclick="closeModal('modal-rule')">Cancel</button>
        </div>
    </div>
</div>

<!-- ==================== ATTACH MODAL ==================== -->
<div class="ss-modal" id="modal-attach" style="display:none">
    <div class="ss-modal-content" style="max-width:480px">
        <div class="ss-modal-header">
            <h2>Attach to Instance</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-attach')">&times;</button>
        </div>
        <div class="ec2-form-row">
            <label>Instance ID</label>
            <input class="ec2-input" id="attach-instance" placeholder="e.g. mc1-kube0001a3f2">
        </div>
        <div class="ec2-form-actions">
            <button class="ec2-btn ec2-btn-primary" onclick="doAttach()">Attach</button>
            <button class="ec2-btn" onclick="closeModal('modal-attach')">Cancel</button>
        </div>
    </div>
</div>

</main>
</div>

<script src="/app/js/vms-icons.js"></script>
<script src="/app/js/vms-core.js"></script>
<script>
var SG_API = '/api/security-groups/v1/index.php';
var allGroups = [];
var selectedSg = null;

// ── API helpers ──

function sgGet(action, params) {
    var url = SG_API + '?action=' + action;
    if (params) Object.keys(params).forEach(function(k) {
        url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
    });
    return ssApi('GET', url);
}

function sgPost(action, body) {
    return fetch(SG_API + '?action=' + action, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: JSON.stringify(body)
    }).then(function(r) { return r.json(); });
}

// ── Load & Render ──

function loadGroups() {
    document.getElementById('sg-table').innerHTML = '<p class="ec2-loading">Loading security groups...</p>';
    sgGet('list').then(function(d) {
        if (!d || !d.groups) { document.getElementById('sg-table').innerHTML = '<p class="ec2-empty">Failed to load security groups.</p>'; return; }
        allGroups = d.groups;
        document.getElementById('sg-count').textContent = '(' + d.total + ')';
        renderGroups(allGroups);
    });
}

function renderGroups(groups) {
    if (!groups.length) {
        document.getElementById('sg-table').innerHTML = '<p class="ec2-empty">No security groups found. Create one to get started.</p>';
        return;
    }
    var html = '<table class="ec2-grid"><tr><th class="ec2-check-col"></th><th>Name</th><th>Group ID</th><th>Description</th><th>Inbound Rules</th><th>Outbound Rules</th><th>Instances</th><th>Created</th></tr>';
    groups.forEach(function(g) {
        var sel = selectedSg && selectedSg.id == g.id;
        var gid = 'sg-' + String(g.id).padStart(5, '0');
        html += '<tr class="ec2-row' + (sel ? ' ec2-row-selected' : '') + '" onclick="selectGroup(' + g.id + ')">'
            + '<td class="ec2-check-col"><input type="radio" name="sg-sel"' + (sel ? ' checked' : '') + '></td>'
            + '<td><strong>' + esc(g.name) + '</strong></td>'
            + '<td class="ec2-mono">' + esc(gid) + '</td>'
            + '<td>' + esc(g.description || '-') + '</td>'
            + '<td>' + (g.rule_count || 0) + '</td>'
            + '<td>' + (g.rule_count || 0) + '</td>'
            + '<td>' + (g.instance_count || 0) + '</td>'
            + '<td style="font-size:.78rem">' + esc(g.created_at || '-') + '</td>'
            + '</tr>';
    });
    document.getElementById('sg-table').innerHTML = html + '</table>';
}

function filterGroups() {
    var q = document.getElementById('sg-filter').value.toLowerCase();
    if (!q) { renderGroups(allGroups); return; }
    renderGroups(allGroups.filter(function(g) {
        return (g.name || '').toLowerCase().indexOf(q) >= 0
            || (g.description || '').toLowerCase().indexOf(q) >= 0;
    }));
}

// ── Selection & Detail ──

function selectGroup(id) {
    selectedSg = allGroups.find(function(g) { return g.id == id; });
    document.getElementById('btn-delete-sg').disabled = !selectedSg;
    renderGroups(allGroups.filter(function(g) {
        var q = document.getElementById('sg-filter').value.toLowerCase();
        if (!q) return true;
        return (g.name || '').toLowerCase().indexOf(q) >= 0 || (g.description || '').toLowerCase().indexOf(q) >= 0;
    }));
    loadGroupDetail(id);
}

function loadGroupDetail(id) {
    var panel = document.getElementById('sg-detail-panel');
    panel.style.display = 'block';
    document.getElementById('sg-detail-body').innerHTML = '<p class="ec2-loading">Loading details...</p>';

    sgGet('get', { id: id }).then(function(d) {
        if (d.error) { document.getElementById('sg-detail-body').innerHTML = '<p class="ec2-empty">' + esc(d.error) + '</p>'; return; }
        document.getElementById('sg-detail-title').textContent = d.name + ' (sg-' + String(d.id).padStart(5, '0') + ')';
        var html = '<div style="display:flex;gap:.5rem;margin-bottom:1rem">'
            + '<button class="ec2-btn ec2-btn-primary ec2-btn-sm" onclick="showRuleModal()">Add rule</button>'
            + '<button class="ec2-btn ec2-btn-sm" onclick="showAttachModal()">Attach to instance</button>'
            + '</div>';

        // Inbound rules
        html += '<h3 style="font-size:.88rem;margin:.75rem 0 .4rem">Inbound Rules</h3>';
        html += renderRules(d.rules_inbound || []);

        // Outbound rules
        html += '<h3 style="font-size:.88rem;margin:.75rem 0 .4rem">Outbound Rules</h3>';
        html += renderRules(d.rules_outbound || []);

        // Attached instances
        html += '<h3 style="font-size:.88rem;margin:.75rem 0 .4rem">Attached Instances</h3>';
        if (d.instances && d.instances.length) {
            html += '<table class="ec2-grid"><tr><th>Instance ID</th><th>Attached</th><th>Actions</th></tr>';
            d.instances.forEach(function(inst) {
                html += '<tr><td class="ec2-mono">' + esc(inst.instance_id) + '</td>'
                    + '<td style="font-size:.78rem">' + esc(inst.attached_at || '-') + '</td>'
                    + '<td><button class="ec2-btn ec2-btn-danger ec2-btn-sm" onclick="doDetach(\'' + esc(inst.instance_id) + '\')">Detach</button></td></tr>';
            });
            html += '</table>';
        } else {
            html += '<p class="ec2-muted">No instances attached.</p>';
        }

        document.getElementById('sg-detail-body').innerHTML = html;
    });
}

function renderRules(rules) {
    if (!rules.length) return '<p class="ec2-muted">No rules configured.</p>';
    var html = '<table class="ec2-grid"><tr><th>Protocol</th><th>Port Range</th><th>Source / CIDR</th><th>Description</th><th>Actions</th></tr>';
    rules.forEach(function(r) {
        var portRange = r.protocol === 'icmp' ? 'N/A' : (r.protocol === 'all' ? 'All' : r.port_from + ' - ' + r.port_to);
        html += '<tr>'
            + '<td><code>' + esc(r.protocol.toUpperCase()) + '</code></td>'
            + '<td class="ec2-mono">' + esc(portRange) + '</td>'
            + '<td class="ec2-mono">' + esc(r.cidr || '0.0.0.0/0') + '</td>'
            + '<td>' + esc(r.description || '-') + '</td>'
            + '<td><button class="ec2-btn ec2-btn-danger ec2-btn-sm" onclick="doDeleteRule(' + r.id + ')">Delete</button></td>'
            + '</tr>';
    });
    return html + '</table>';
}

function toggleDetail() {
    var body = document.getElementById('sg-detail-body');
    var toggle = document.getElementById('sg-detail-toggle');
    if (body.style.display === 'none') {
        body.style.display = 'block';
        toggle.innerHTML = '&#9660;';
    } else {
        body.style.display = 'none';
        toggle.innerHTML = '&#9654;';
    }
}

// ── Modals ──

function showCreateModal() { openModal('modal-create'); document.getElementById('create-name').focus(); }
function showRuleModal() { openModal('modal-rule'); }
function showAttachModal() { openModal('modal-attach'); document.getElementById('attach-instance').focus(); }

function onProtocolChange() {
    var proto = document.getElementById('rule-protocol').value;
    var disabled = proto === 'icmp' || proto === 'all';
    document.getElementById('rule-port-from').disabled = disabled;
    document.getElementById('rule-port-to').disabled = disabled;
    if (proto === 'all') {
        document.getElementById('rule-port-from').value = '0';
        document.getElementById('rule-port-to').value = '65535';
    } else if (proto === 'icmp') {
        document.getElementById('rule-port-from').value = '';
        document.getElementById('rule-port-to').value = '';
    }
}

// ── Actions ──

function doCreate() {
    var name = document.getElementById('create-name').value.trim();
    var desc = document.getElementById('create-desc').value.trim();
    if (!name) { ssToast('Name is required', 'error'); return; }
    sgPost('create', { name: name, description: desc }).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        closeModal('modal-create');
        document.getElementById('create-name').value = '';
        document.getElementById('create-desc').value = '';
        ssToast('Security group created', 'ok');
        loadGroups();
    });
}

function deleteSg() {
    if (!selectedSg) return;
    if (!confirm('Delete security group "' + selectedSg.name + '"? This will also delete all rules.')) return;
    sgPost('delete', { id: selectedSg.id }).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        selectedSg = null;
        document.getElementById('sg-detail-panel').style.display = 'none';
        document.getElementById('btn-delete-sg').disabled = true;
        ssToast('Security group deleted', 'ok');
        loadGroups();
    });
}

function doAddRule() {
    if (!selectedSg) return;
    var body = {
        security_group_id: selectedSg.id,
        direction: document.getElementById('rule-direction').value,
        protocol: document.getElementById('rule-protocol').value,
        port_from: parseInt(document.getElementById('rule-port-from').value) || 0,
        port_to: parseInt(document.getElementById('rule-port-to').value) || 0,
        cidr: document.getElementById('rule-cidr').value.trim() || '0.0.0.0/0',
        description: document.getElementById('rule-desc').value.trim()
    };
    sgPost('add-rule', body).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        closeModal('modal-rule');
        ssToast('Rule added', 'ok');
        loadGroupDetail(selectedSg.id);
        loadGroups();
    });
}

function doDeleteRule(ruleId) {
    if (!confirm('Delete this rule?')) return;
    sgPost('delete-rule', { rule_id: ruleId }).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        ssToast('Rule deleted', 'ok');
        if (selectedSg) { loadGroupDetail(selectedSg.id); loadGroups(); }
    });
}

function doAttach() {
    if (!selectedSg) return;
    var instId = document.getElementById('attach-instance').value.trim();
    if (!instId) { ssToast('Instance ID is required', 'error'); return; }
    sgPost('attach', { security_group_id: selectedSg.id, instance_id: instId }).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        closeModal('modal-attach');
        document.getElementById('attach-instance').value = '';
        ssToast('Attached to instance', 'ok');
        loadGroupDetail(selectedSg.id);
        loadGroups();
    });
}

function doDetach(instanceId) {
    if (!selectedSg) return;
    if (!confirm('Detach from instance ' + instanceId + '?')) return;
    sgPost('detach', { security_group_id: selectedSg.id, instance_id: instanceId }).then(function(d) {
        if (d.error) { ssToast(d.error, 'error'); return; }
        ssToast('Detached from instance', 'ok');
        loadGroupDetail(selectedSg.id);
        loadGroups();
    });
}

// ── Init ──
window.addEventListener('load', loadGroups);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

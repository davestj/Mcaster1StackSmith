<?php
$page_id    = 'podaf';
$page_title = 'PODAF — Policies';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">

<div class="page-header">
    <h1>PODAF Policies</h1>
    <p>Policy bundles pushed from StackSmith to BackDraft hubs, then served to matching agents via <code>/agent/v1/config</code>. Scope: global, cluster, namespace, or specific agent.</p>
</div>

<div class="ec2-action-bar" style="margin-bottom:1rem">
    <div class="ec2-action-left">
        <button class="ec2-btn ec2-btn-primary" onclick="openPolicyModal()">New Policy</button>
    </div>
    <div class="ec2-action-right">
        <a href="/podaf.php" class="ec2-btn">← Back to PODAF</a>
        <button class="ec2-btn" onclick="loadPolicies()">Refresh</button>
    </div>
</div>

<div class="ec2-panel">
    <div class="ec2-panel-body" style="padding:0">
        <table class="ec2-table" id="pol-tbl">
            <thead>
                <tr>
                    <th>Name</th><th>Scope</th><th>WAF Mode</th><th>Threshold</th>
                    <th>Revision</th><th>Enabled</th><th>Updated</th><th>Actions</th>
                </tr>
            </thead>
            <tbody><tr><td colspan="8" style="text-align:center;color:#888">Loading…</td></tr></tbody>
        </table>
    </div>
</div>

<!-- Policy modal -->
<div id="pol-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:999;align-items:center;justify-content:center">
    <div style="background:#fff;border-radius:8px;padding:1.5rem;width:min(640px,95vw);max-height:90vh;overflow:auto">
        <h2 id="pol-modal-title">New Policy</h2>
        <input type="hidden" id="pol-id">
        <div class="ec2-form-row"><label>Name</label><input id="pol-name" required></div>
        <div class="ec2-form-row"><label>Description</label><input id="pol-desc"></div>
        <div class="ec2-form-row" style="display:flex;gap:.5rem">
            <div style="flex:1"><label>Scope type</label>
                <select id="pol-scope-type">
                    <option value="global">global</option>
                    <option value="cluster">cluster</option>
                    <option value="namespace">namespace</option>
                    <option value="agent">agent</option>
                    <option value="mode">mode</option>
                </select>
            </div>
            <div style="flex:2"><label>Scope value</label><input id="pol-scope-value" placeholder="(e.g. mc1ks or prod/api)"></div>
        </div>
        <div class="ec2-form-row" style="display:flex;gap:.5rem">
            <div style="flex:1"><label>WAF Mode</label>
                <select id="pol-mode">
                    <option value="learning">learning</option>
                    <option value="active">active</option>
                    <option value="disabled">disabled</option>
                </select>
            </div>
            <div style="flex:1"><label>Threat threshold</label>
                <input id="pol-threshold" type="number" min="0" max="255" value="75">
            </div>
        </div>
        <div class="ec2-form-row"><label>Rules JSON (optional — copied as-is to agents)</label>
            <textarea id="pol-rules" rows="5" style="width:100%;font-family:monospace" placeholder='[]'></textarea>
        </div>
        <div class="ec2-form-row"><label>Blacklist JSON (IPs + UAs)</label>
            <textarea id="pol-blacklist" rows="4" style="width:100%;font-family:monospace" placeholder='{"ips":[],"agents":[]}'></textarea>
        </div>
        <div class="ec2-form-row"><label><input type="checkbox" id="pol-enabled" checked> Enabled</label></div>
        <div style="display:flex;gap:.5rem;justify-content:flex-end;margin-top:1rem">
            <button class="ec2-btn" onclick="closePolicyModal()">Cancel</button>
            <button class="ec2-btn ec2-btn-primary" onclick="savePolicy()">Save</button>
        </div>
    </div>
</div>

<script>
function apiGet(a,p){return fetch('/api/podaf/v1/?'+new URLSearchParams(Object.assign({action:a},p||{})),{credentials:'same-origin'}).then(r=>r.json());}
function apiPost(a,p){return fetch('/api/podaf/v1/',{method:'POST',credentials:'same-origin',body:new URLSearchParams(Object.assign({action:a},p||{}))}).then(r=>r.json());}

function loadPolicies() {
    apiGet('policies').then(r => {
        const tb = document.querySelector('#pol-tbl tbody');
        if (!r || !r.policies || !r.policies.length) {
            tb.innerHTML = '<tr><td colspan="8" style="text-align:center;color:#888">No policies yet.</td></tr>';
            return;
        }
        tb.innerHTML = r.policies.map(p =>
            '<tr>' +
            '<td><strong>' + p.name + '</strong></td>' +
            '<td>' + p.scope_type + (p.scope_value ? ': ' + p.scope_value : '') + '</td>' +
            '<td><span class="ec2-pill">' + p.waf_mode + '</span></td>' +
            '<td>' + p.threat_threshold + '</td>' +
            '<td>r' + p.revision + '</td>' +
            '<td>' + (p.enabled ? 'Yes' : 'No') + '</td>' +
            '<td>' + (p.updated_at || '—') + '</td>' +
            '<td>' +
              '<button class="ec2-btn ec2-btn-sm" onclick="editPolicy(' + p.id + ')">Edit</button> ' +
              '<button class="ec2-btn ec2-btn-sm" onclick="pushPolicy(' + p.id + ')">Push</button> ' +
              '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deletePolicy(' + p.id + ',\'' + p.name + '\')">Delete</button>' +
            '</td>' +
            '</tr>'
        ).join('');
    });
}

function openPolicyModal() {
    document.getElementById('pol-modal-title').textContent = 'New Policy';
    ['pol-id','pol-name','pol-desc','pol-scope-value','pol-rules','pol-blacklist'].forEach(id => document.getElementById(id).value = '');
    document.getElementById('pol-scope-type').value = 'global';
    document.getElementById('pol-mode').value = 'learning';
    document.getElementById('pol-threshold').value = '75';
    document.getElementById('pol-enabled').checked = true;
    document.getElementById('pol-modal').style.display = 'flex';
}
function closePolicyModal() { document.getElementById('pol-modal').style.display = 'none'; }

function editPolicy(id) {
    apiGet('policy-get', {id}).then(p => {
        if (!p || !p.id) { alert('Load failed'); return; }
        document.getElementById('pol-modal-title').textContent = 'Edit Policy: ' + p.name;
        document.getElementById('pol-id').value = p.id;
        document.getElementById('pol-name').value = p.name;
        document.getElementById('pol-desc').value = p.description || '';
        document.getElementById('pol-scope-type').value = p.scope_type;
        document.getElementById('pol-scope-value').value = p.scope_value || '';
        document.getElementById('pol-mode').value = p.waf_mode;
        document.getElementById('pol-threshold').value = p.threat_threshold;
        document.getElementById('pol-rules').value = p.rules_json || '';
        document.getElementById('pol-blacklist').value = p.blacklist_json || '';
        document.getElementById('pol-enabled').checked = !!p.enabled;
        document.getElementById('pol-modal').style.display = 'flex';
    });
}

function savePolicy() {
    const payload = {
        id:              document.getElementById('pol-id').value,
        name:            document.getElementById('pol-name').value.trim(),
        description:     document.getElementById('pol-desc').value,
        scope_type:      document.getElementById('pol-scope-type').value,
        scope_value:     document.getElementById('pol-scope-value').value,
        waf_mode:        document.getElementById('pol-mode').value,
        threat_threshold: document.getElementById('pol-threshold').value,
        rules_json:      document.getElementById('pol-rules').value,
        blacklist_json:  document.getElementById('pol-blacklist').value,
        enabled:         document.getElementById('pol-enabled').checked ? 1 : 0,
    };
    if (!payload.name) { alert('Name required'); return; }
    apiPost('policy-save', payload).then(r => {
        if (r && r.ok) { closePolicyModal(); loadPolicies(); }
        else { alert((r && r.error) || 'Save failed'); }
    });
}
function pushPolicy(id) { apiPost('policy-push', {id}).then(r => alert(r && r.note ? r.note : 'Pushed')); }
function deletePolicy(id, name) {
    if (!confirm('Delete policy "' + name + '"?')) return;
    apiPost('policy-delete', {id}).then(() => loadPolicies());
}
loadPolicies();
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

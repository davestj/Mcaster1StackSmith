<?php
$page_id    = 'podaf';
$page_title = 'PODAF — Agents';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">

<div class="page-header">
    <h1>PODAF Agents</h1>
    <p>Every enrolled mc1bd-agent across all BackDraft hubs. Filter by mode, cluster, or status.</p>
</div>

<!-- Filters -->
<div class="ec2-action-bar" style="margin-bottom:1rem">
    <div class="ec2-action-left">
        <select id="f-mode"    onchange="loadAgents()">
            <option value="">All modes</option>
            <option value="shipper">shipper</option>
            <option value="waf">waf</option>
            <option value="podaf">podaf</option>
        </select>
        <select id="f-status" onchange="loadAgents()">
            <option value="">All statuses</option>
            <option value="active">active</option>
            <option value="pending">pending</option>
            <option value="stale">stale</option>
            <option value="disabled">disabled</option>
            <option value="revoked">revoked</option>
        </select>
        <input id="f-cluster" placeholder="cluster (optional)" oninput="loadAgents()" style="padding:.3rem .5rem">
    </div>
    <div class="ec2-action-right">
        <a href="/podaf.php" class="ec2-btn">← Back to PODAF</a>
        <button class="ec2-btn" onclick="loadAgents()">Refresh</button>
    </div>
</div>

<div class="ec2-panel">
    <div class="ec2-panel-body" style="padding:0">
        <table class="ec2-table" id="agents-tbl">
            <thead>
                <tr>
                    <th>Agent ID</th><th>Host</th><th>Mode</th><th>Version</th>
                    <th>Cluster / Namespace</th><th>OS/Arch</th>
                    <th>Events</th><th>Threats</th>
                    <th>Last Seen</th><th>Status</th><th>Actions</th>
                </tr>
            </thead>
            <tbody><tr><td colspan="11" style="text-align:center;color:#888">Loading…</td></tr></tbody>
        </table>
    </div>
</div>

<script>
function qs(params) { return new URLSearchParams(params).toString(); }
function apiGet(action, params) {
    return fetch('/api/podaf/v1/?' + qs(Object.assign({action}, params || {})), {credentials:'same-origin'})
        .then(r => r.json());
}
function apiPost(action, params) {
    const body = new URLSearchParams(Object.assign({action}, params || {}));
    return fetch('/api/podaf/v1/', {method:'POST', credentials:'same-origin', body})
        .then(r => r.json());
}

function loadAgents() {
    const mode    = document.getElementById('f-mode').value;
    const status  = document.getElementById('f-status').value;
    const cluster = document.getElementById('f-cluster').value;
    apiGet('agents', {mode, status, cluster}).then(r => {
        const tb = document.querySelector('#agents-tbl tbody');
        if (!r || !r.agents || !r.agents.length) {
            tb.innerHTML = '<tr><td colspan="11" style="text-align:center;color:#888">No agents match.</td></tr>';
            return;
        }
        tb.innerHTML = r.agents.map(a =>
            '<tr>' +
            '<td><code>' + a.agent_id + '</code></td>' +
            '<td>' + (a.hostname || '—') + '</td>' +
            '<td><span class="ec2-pill">' + a.mode + '</span></td>' +
            '<td>' + (a.version || '—') + '</td>' +
            '<td>' + (a.cluster || '—') + (a.namespace ? ' / ' + a.namespace : '') + '</td>' +
            '<td>' + (a.os || '') + ' / ' + (a.arch || '') + '</td>' +
            '<td>' + a.events_ingested + '</td>' +
            '<td>' + a.threats_ingested + '</td>' +
            '<td>' + (a.last_seen_at || '—') + '</td>' +
            '<td><span class="ec2-badge ec2-badge-' + a.status + '">' + a.status + '</span></td>' +
            '<td>' +
              '<button class="ec2-btn ec2-btn-sm" onclick="disableAgent(\'' + a.agent_id + '\')">Disable</button> ' +
              '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="revokeAgent(\'' + a.agent_id + '\')">Revoke</button>' +
            '</td>' +
            '</tr>'
        ).join('');
    });
}

function disableAgent(id) {
    if (!confirm('Disable agent ' + id + '?')) return;
    apiPost('agent-disable', {agent_id:id}).then(() => loadAgents());
}
function revokeAgent(id) {
    if (!confirm('REVOKE agent ' + id + '? Certificate will be blacklisted.')) return;
    apiPost('agent-revoke', {agent_id:id}).then(() => loadAgents());
}
loadAgents();
setInterval(loadAgents, 30000);
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

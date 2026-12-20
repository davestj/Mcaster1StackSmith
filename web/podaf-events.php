<?php
$page_id    = 'podaf';
$page_title = 'PODAF — Events';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">

<div class="page-header">
    <h1>PODAF Events</h1>
    <p>Live WAF event stream from all enrolled agents. 24h rollup + filterable detail table.</p>
</div>

<!-- 24h summary -->
<div class="ec2-panel" style="margin-bottom:1rem">
    <div class="ec2-panel-header"><h3>Last 24h</h3></div>
    <div class="ec2-panel-body">
        <div style="display:flex;gap:2rem;flex-wrap:wrap">
            <div><h4>By Action</h4><div id="sum-actions">…</div></div>
            <div><h4>Top Sites</h4><div id="sum-sites">…</div></div>
            <div><h4>Top Source IPs</h4><div id="sum-ips">…</div></div>
        </div>
    </div>
</div>

<!-- Filters -->
<div class="ec2-action-bar" style="margin-bottom:1rem">
    <div class="ec2-action-left">
        <input  id="f-agent"     placeholder="agent_id (optional)" oninput="loadEvents()" style="padding:.3rem .5rem">
        <select id="f-action"    onchange="loadEvents()">
            <option value="">All actions</option>
            <option value="pass">pass</option>
            <option value="log">log</option>
            <option value="flag">flag</option>
            <option value="block">block</option>
            <option value="challenge">challenge</option>
        </select>
        <input  id="f-min-score" type="number" min="0" max="255" placeholder="min score"
                onchange="loadEvents()" style="padding:.3rem .5rem;width:100px">
        <select id="f-limit" onchange="loadEvents()">
            <option value="100">100</option>
            <option value="500">500</option>
            <option value="1000">1000</option>
        </select>
    </div>
    <div class="ec2-action-right">
        <a href="/podaf.php" class="ec2-btn">← Back</a>
        <button class="ec2-btn" onclick="loadAll()">Refresh</button>
    </div>
</div>

<div class="ec2-panel">
    <div class="ec2-panel-body" style="padding:0">
        <table class="ec2-table" id="ev-tbl">
            <thead>
                <tr>
                    <th>Time</th><th>Agent</th><th>Site</th><th>Method</th>
                    <th>Path</th><th>Source IP</th><th>Status</th>
                    <th>Rules</th><th>Score</th><th>Action</th>
                </tr>
            </thead>
            <tbody><tr><td colspan="10" style="text-align:center;color:#888">Loading…</td></tr></tbody>
        </table>
    </div>
</div>

<script>
function apiGet(a,p){return fetch('/api/podaf/v1/?'+new URLSearchParams(Object.assign({action:a},p||{})),{credentials:'same-origin'}).then(r=>r.json());}

function loadSummary() {
    apiGet('events-summary').then(s => {
        const fmt = rows => rows && rows.length
            ? rows.map(r => '<div>' + (r.site ?? r.src_ip ?? r.action_taken) + ': <strong>' + r.cnt + '</strong>' + (r.max_score ? ' (max ' + r.max_score + ')' : '') + '</div>').join('')
            : '<em style="color:#888">none</em>';
        document.getElementById('sum-actions').innerHTML = fmt(s && s.by_action);
        document.getElementById('sum-sites').innerHTML   = fmt(s && s.top_sites);
        document.getElementById('sum-ips').innerHTML     = fmt(s && s.top_src_ips);
    });
}

function loadEvents() {
    const params = {
        limit:        document.getElementById('f-limit').value,
        agent_id:     document.getElementById('f-agent').value,
        action_taken: document.getElementById('f-action').value,
        min_score:    document.getElementById('f-min-score').value || 0,
    };
    apiGet('events', params).then(r => {
        const tb = document.querySelector('#ev-tbl tbody');
        if (!r || !r.events || !r.events.length) {
            tb.innerHTML = '<tr><td colspan="10" style="text-align:center;color:#888">No events.</td></tr>';
            return;
        }
        tb.innerHTML = r.events.map(e =>
            '<tr>' +
            '<td>' + e.occurred_at + '</td>' +
            '<td><code>' + e.agent_id + '</code></td>' +
            '<td>' + (e.site || '—') + '</td>' +
            '<td>' + e.method + '</td>' +
            '<td><code style="font-size:.85em">' + e.path.substring(0,80) + '</code></td>' +
            '<td>' + e.src_ip + '</td>' +
            '<td>' + e.status + '</td>' +
            '<td>' + (e.matched_rules || '—') + '</td>' +
            '<td>' + e.score + '</td>' +
            '<td><span class="ec2-badge ec2-badge-' + e.action_taken + '">' + e.action_taken + '</span></td>' +
            '</tr>'
        ).join('');
    });
}

function loadAll() { loadSummary(); loadEvents(); }
loadAll();
setInterval(loadAll, 15000);
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

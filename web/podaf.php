<?php
$page_id    = 'podaf';
$page_title = 'PODAF — Pod Application Firewall';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">

<div class="page-header">
    <h1>PODAF <span style="font-size:.7em;color:#666">(Pod Application Firewall)</span></h1>
    <p>
        Distributed mc1bd-agent fleet management. One pane of glass for every
        BackDraft hub, every enrolled agent (VM / DaemonSet / pod sidecar),
        every policy revision, and every threat event flowing in from the edge.
        <em>PODAF coined by Dave St. John.</em>
    </p>
</div>

<!-- ── Stat cards ── -->
<div class="ec2-stat-grid" id="podaf-stats" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:0.75rem;margin-bottom:1rem">
    <div class="ec2-stat-card"><div class="ec2-stat-label">Active Agents</div><div class="ec2-stat-value" id="st-active">—</div><div class="ec2-stat-sub" id="st-total-agents">of — total</div></div>
    <div class="ec2-stat-card"><div class="ec2-stat-label">Hubs Online</div><div class="ec2-stat-value" id="st-hubs">—</div><div class="ec2-stat-sub">BackDraft endpoints</div></div>
    <div class="ec2-stat-card"><div class="ec2-stat-label">Policies</div><div class="ec2-stat-value" id="st-policies">—</div><div class="ec2-stat-sub" id="st-policy-enabled">— enabled</div></div>
    <div class="ec2-stat-card"><div class="ec2-stat-label">Events (24h)</div><div class="ec2-stat-value" id="st-events">—</div><div class="ec2-stat-sub" id="st-threats">— flagged</div></div>
</div>

<!-- ── Quick nav ── -->
<div class="ec2-action-bar" style="margin-bottom:1rem">
    <div class="ec2-action-left">
        <a href="/podaf-agents.php"   class="ec2-btn ec2-btn-primary">Agents</a>
        <a href="/podaf-policies.php" class="ec2-btn">Policies</a>
        <a href="/podaf-events.php"   class="ec2-btn">Events</a>
        <a href="/podaf-hubs.php"     class="ec2-btn">Hubs</a>
    </div>
    <div class="ec2-action-right">
        <button class="ec2-btn" onclick="refreshStats()">Refresh</button>
    </div>
</div>

<!-- ── Fleet by mode ── -->
<div class="ec2-panel" style="margin-bottom:1rem">
    <div class="ec2-panel-header"><h3>Fleet by Mode</h3></div>
    <div class="ec2-panel-body" id="by-mode">Loading…</div>
</div>

<!-- ── Recent events ── -->
<div class="ec2-panel">
    <div class="ec2-panel-header">
        <h3>Recent Events (top 20)</h3>
        <a href="/podaf-events.php" class="ec2-btn ec2-btn-sm">View All →</a>
    </div>
    <div class="ec2-panel-body">
        <table class="ec2-table" id="recent-events">
            <thead>
                <tr><th>Time</th><th>Agent</th><th>Site</th><th>Method</th><th>Path</th><th>IP</th><th>Score</th><th>Action</th></tr>
            </thead>
            <tbody><tr><td colspan="8" style="text-align:center;color:#888">Loading…</td></tr></tbody>
        </table>
    </div>
</div>

<script>
function apiGet(action, params) {
    const q = new URLSearchParams(Object.assign({action: action}, params || {}));
    return fetch('/api/podaf/v1/?' + q.toString(), {credentials: 'same-origin'})
        .then(r => r.json());
}

function refreshStats() {
    apiGet('stats').then(s => {
        if (!s || !s.agents) return;
        document.getElementById('st-active').textContent     = s.agents.active ?? 0;
        document.getElementById('st-total-agents').textContent = 'of ' + (s.agents.total ?? 0) + ' total';
        document.getElementById('st-hubs').textContent        = (s.hubs && s.hubs.enabled) ?? 0;
        document.getElementById('st-policies').textContent    = (s.policies && s.policies.total) ?? 0;
        document.getElementById('st-policy-enabled').textContent = ((s.policies && s.policies.enabled) ?? 0) + ' enabled';
        document.getElementById('st-events').textContent      = s.events_24h ?? 0;
        document.getElementById('st-threats').textContent     = (s.threats_24h ?? 0) + ' flagged';

        // by mode
        const el = document.getElementById('by-mode');
        if (s.by_mode && s.by_mode.length) {
            el.innerHTML = s.by_mode.map(m =>
                '<span class="ec2-pill">' + (m.mode || '—') + ': <strong>' + m.cnt + '</strong></span>'
            ).join(' ');
        } else {
            el.innerHTML = '<span style="color:#888">No agents enrolled yet.</span>';
        }
    });

    apiGet('events', {limit: 20}).then(r => {
        const tb = document.querySelector('#recent-events tbody');
        if (!r || !r.events || !r.events.length) {
            tb.innerHTML = '<tr><td colspan="8" style="text-align:center;color:#888">No events yet.</td></tr>';
            return;
        }
        tb.innerHTML = r.events.map(e =>
            '<tr>' +
            '<td>' + e.occurred_at + '</td>' +
            '<td><code>' + e.agent_id + '</code></td>' +
            '<td>' + (e.site || '—') + '</td>' +
            '<td>' + e.method + '</td>' +
            '<td><code>' + e.path.substring(0, 60) + '</code></td>' +
            '<td>' + e.src_ip + '</td>' +
            '<td>' + e.score + '</td>' +
            '<td><span class="ec2-badge ec2-badge-' + e.action_taken + '">' + e.action_taken + '</span></td>' +
            '</tr>'
        ).join('');
    });
}
refreshStats();
setInterval(refreshStats, 15000);
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

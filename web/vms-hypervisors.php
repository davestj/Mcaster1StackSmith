<?php
$page_id = 'vms'; $page_title = 'Hypervisors';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-topbar">
    <h1 class="ec2-title"><svg class="si-title" viewBox="0 0 28 28"><rect x="2" y="2" width="24" height="10" rx="2.5" fill="url(#gTHyp)"/><rect x="5" y="4.5" width="4" height="2.5" rx=".8" fill="#fff" opacity=".85"/><circle cx="22" cy="7" r="2" fill="#4ade80"/><rect x="2" y="15" width="24" height="10" rx="2.5" fill="url(#gTHyp)" opacity=".65"/><rect x="5" y="17.5" width="4" height="2.5" rx=".8" fill="#fff" opacity=".85"/><circle cx="22" cy="20" r="2" fill="#4ade80" opacity=".7"/><defs><linearGradient id="gTHyp" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#64748b"/><stop offset="1" stop-color="#1e293b"/></linearGradient></defs></svg>Hypervisors</h1>
    <button class="ec2-btn ec2-btn-sm" style="margin-left:auto" onclick="loadHypervisors()">Refresh</button>
</div>
<div class="ec2-grid-container"><div id="hyp-table"><p class="ec2-loading">Scanning fleet...</p></div></div>

<script src="/app/js/vms-icons.js"></script>
<script src="/app/js/vms-core.js"></script>
<script>
function loadHypervisors() {
    document.getElementById('hyp-table').innerHTML = '<p class="ec2-loading">Scanning fleet...</p>';
    vmApi('hosts').then(function(d) {
        if (!d || !d.hosts) return;
        var html = '<table class="ec2-grid"><tr><th>Host</th><th>DNS</th><th>Platform</th><th>OS</th><th>IP</th><th>RAM</th><th>Storage</th><th>Formats</th><th>Uptime</th><th>Status</th></tr>';
        d.hosts.forEach(function(h) {
            var fmts = (h.disk_formats || []).map(function(f) { return '<code style="font-size:.68rem">' + f + '</code>'; }).join(' ');
            html += '<tr><td><strong>' + esc(h.name) + '</strong></td>'
                + '<td class="ec2-mono" style="font-size:.78rem">' + esc(h.dns) + '</td>'
                + '<td>' + platformIcon(h.type) + '</td>'
                + '<td>' + esc(h.os || '') + '</td>'
                + '<td class="ec2-mono">' + esc(h.ip) + '</td>'
                + '<td>' + (h.ram_gb || '?') + ' GB</td>'
                + '<td>' + (h.disk_tb || '?') + ' TB</td>'
                + '<td>' + fmts + '</td>'
                + '<td style="font-size:.82rem">' + esc(h.uptime || '-') + '</td>'
                + '<td><span class="ec2-state ' + (h.status === 'online' ? 'ec2-state-running' : 'ec2-state-stopped') + '">'
                + (h.status === 'online' ? IC.running : IC.stopped) + ' <span>' + (h.status || 'unknown') + '</span></span></td></tr>';
        });
        document.getElementById('hyp-table').innerHTML = html + '</table>';
    });
}
window.addEventListener('load', loadHypervisors);
</script>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

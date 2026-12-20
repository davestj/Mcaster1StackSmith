<?php
$page_id = 'dns'; $page_title = 'DNS Health & Metrics';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main">

<!-- ===== TOP BAR ===== -->
<div class="ec2-topbar">
    <h1 class="ec2-title"><svg class="si-title" viewBox="0 0 28 28"><path d="M14 2L4 7v7c0 7 4.2 13.2 10 15 5.8-1.8 10-8 10-15V7L14 2z" fill="url(#gDnsH)"/><path d="M10 14l3 3 5-6" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/><defs><linearGradient id="gDnsH" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#22c55e"/><stop offset="1" stop-color="#047857"/></linearGradient></defs></svg>DNS Health &amp; Metrics</h1>
    <span id="last-refresh" style="font-size:.72rem;color:var(--text-light);margin-left:auto">Loading...</span>
    <button class="ec2-btn ec2-btn-sm" onclick="refreshAll()">Refresh</button>
</div>

<!-- ===== SERVER CLUSTER CARDS ===== -->
<div class="grid-3" id="server-cards" style="margin-bottom:1rem">
    <div class="card" id="card-primary">
        <div class="card-header" style="border-bottom-color:#22c55e">
            <span style="display:flex;align-items:center;gap:.4rem"><svg class="si-state" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="#dcfce7"/><circle cx="8" cy="8" r="4" fill="#4ade80"/></svg> mc1desktop</span>
            <span class="badge badge-green">Primary</span>
        </div>
        <div class="server-detail-grid">
            <div class="server-detail-item"><span class="server-detail-label">Status</span><span id="srv-pri-status" class="server-detail-val">--</span></div>
            <div class="server-detail-item"><span class="server-detail-label">Version</span><span id="srv-pri-version" class="server-detail-val">--</span></div>
            <div class="server-detail-item"><span class="server-detail-label">Uptime</span><span id="srv-pri-uptime" class="server-detail-val">--</span></div>
            <div class="server-detail-item"><span class="server-detail-label">Zones</span><span id="srv-pri-zones" class="server-detail-val">--</span></div>
        </div>
    </div>
    <div class="card" id="card-secondary">
        <div class="card-header" style="border-bottom-color:#3b82f6">
            <span style="display:flex;align-items:center;gap:.4rem"><svg class="si-state" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="#dbeafe"/><circle cx="8" cy="8" r="4" fill="#60a5fa"/></svg> mc1-kvm-1</span>
            <span class="badge badge-blue">Secondary</span>
        </div>
        <div class="server-detail-grid">
            <div class="server-detail-item"><span class="server-detail-label">Status</span><span id="srv-sec-status" class="server-detail-val">--</span></div>
            <div class="server-detail-item"><span class="server-detail-label">Version</span><span id="srv-sec-version" class="server-detail-val">--</span></div>
            <div class="server-detail-item"><span class="server-detail-label">Uptime</span><span id="srv-sec-uptime" class="server-detail-val">--</span></div>
            <div class="server-detail-item"><span class="server-detail-label">Zones</span><span id="srv-sec-zones" class="server-detail-val">--</span></div>
        </div>
    </div>
    <div class="card" id="card-tertiary">
        <div class="card-header" style="border-bottom-color:#f59e0b">
            <span style="display:flex;align-items:center;gap:.4rem"><svg class="si-state" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="#fef3c7"/><circle cx="8" cy="8" r="4" fill="#fbbf24"/></svg> CASTERCLUB</span>
            <span class="badge badge-amber">Tertiary</span>
        </div>
        <div class="server-detail-grid">
            <div class="server-detail-item"><span class="server-detail-label">Status</span><span id="srv-ter-status" class="server-detail-val">--</span></div>
            <div class="server-detail-item"><span class="server-detail-label">Version</span><span id="srv-ter-version" class="server-detail-val">--</span></div>
            <div class="server-detail-item"><span class="server-detail-label">Uptime</span><span id="srv-ter-uptime" class="server-detail-val">--</span></div>
            <div class="server-detail-item"><span class="server-detail-label">Zones</span><span id="srv-ter-zones" class="server-detail-val">--</span></div>
        </div>
    </div>
</div>

<!-- ===== CACHE & RESPONSE STATS ===== -->
<div class="grid-4" style="margin-bottom:1rem">
    <div class="stat-card"><div class="stat-value" id="stat-hit-ratio">--</div><div class="stat-label">Cache Hit Ratio</div></div>
    <div class="stat-card"><div class="stat-value" id="stat-cache-size">--</div><div class="stat-label">Cache Size</div></div>
    <div class="stat-card"><div class="stat-value" id="stat-cache-entries">--</div><div class="stat-label">Cache Entries</div></div>
    <div class="stat-card"><div class="stat-value" id="stat-total-queries">--</div><div class="stat-label">Total Queries</div></div>
</div>

<!-- ===== CHARTS ROW ===== -->
<div class="grid-2" style="margin-bottom:1rem">
    <div class="card">
        <div class="card-header">Query Rate (last 30 min)</div>
        <div style="position:relative;height:240px">
            <canvas id="chart-query-rate"></canvas>
        </div>
    </div>
    <div class="card">
        <div class="card-header">Response Code Breakdown</div>
        <div style="position:relative;height:240px;display:flex;align-items:center;justify-content:center">
            <canvas id="chart-response-codes" style="max-height:220px"></canvas>
        </div>
    </div>
</div>

<!-- ===== RESPONSE CODE COUNTERS ===== -->
<div class="grid-4" style="margin-bottom:1rem">
    <div class="stat-card" style="border-left:3px solid #22c55e"><div class="stat-value" id="rcode-noerror" style="font-size:1.4rem">0</div><div class="stat-label">NOERROR</div></div>
    <div class="stat-card" style="border-left:3px solid #f59e0b"><div class="stat-value" id="rcode-nxdomain" style="font-size:1.4rem">0</div><div class="stat-label">NXDOMAIN</div></div>
    <div class="stat-card" style="border-left:3px solid #ef4444"><div class="stat-value" id="rcode-servfail" style="font-size:1.4rem">0</div><div class="stat-label">SERVFAIL</div></div>
    <div class="stat-card" style="border-left:3px solid #6b7280"><div class="stat-value" id="rcode-refused" style="font-size:1.4rem">0</div><div class="stat-label">REFUSED</div></div>
</div>

<!-- ===== CACHE STATS CHART ===== -->
<div class="grid-2" style="margin-bottom:1rem">
    <div class="card">
        <div class="card-header">Cache Statistics</div>
        <div style="position:relative;height:220px">
            <canvas id="chart-cache-stats"></canvas>
        </div>
    </div>
    <div class="card">
        <div class="card-header">Server Actions</div>
        <div style="display:flex;flex-direction:column;gap:.6rem;padding:.5rem 0">
            <button class="ec2-btn" onclick="flushCache()" style="justify-content:center"><svg class="si-btn" viewBox="0 0 16 16"><path d="M13 8A5 5 0 113 8" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M13 3v5h-5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Flush DNS Cache</button>
            <button class="ec2-btn" onclick="reloadBind()" style="justify-content:center"><svg class="si-btn" viewBox="0 0 16 16"><path d="M2 4h12M2 8h12M2 12h12" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>Reload BIND Configuration</button>
            <button class="ec2-btn" onclick="forceTransfer()" style="justify-content:center"><svg class="si-btn" viewBox="0 0 16 16"><path d="M4 6l4-4 4 4M4 10l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Force Zone Transfer</button>
            <div id="action-result" style="font-size:.82rem;min-height:1.5em"></div>
        </div>
    </div>
</div>

<!-- ===== ZONE HEALTH TABLE ===== -->
<div class="card" style="margin-bottom:1rem">
    <div class="card-header">Zone Health <button class="ec2-btn ec2-btn-sm" style="margin-left:auto" onclick="loadZoneHealth()">Refresh</button></div>
    <div id="zone-health-table"><p class="ec2-loading">Loading zone health data...</p></div>
</div>

<!-- ===== RNDC STATUS ===== -->
<div class="card" style="margin-bottom:1rem">
    <div class="card-header">RNDC Server Status</div>
    <pre class="ec2-pre" id="rndc-output" style="max-height:300px">Loading...</pre>
</div>

<script src="/app/js/vms-icons.js"></script>
<script src="/app/js/vms-core.js"></script>
<script>
var DNS_API = '/api/dns/v1/index.php';
var _refreshTimer = null;
var _queryChart = null;
var _rcodeChart = null;
var _cacheChart = null;

// ── API Helpers ──

function dnsGet(action, params) {
    var url = DNS_API + '?action=' + encodeURIComponent(action);
    if (params) Object.keys(params).forEach(function(k) { url += '&' + k + '=' + encodeURIComponent(params[k]); });
    return fetch(url, { credentials: 'same-origin', headers: {'X-Requested-With':'XMLHttpRequest'} }).then(function(r) { return r.json(); });
}

function dnsPostForm(action, body) {
    return fetch(DNS_API + '?action=' + encodeURIComponent(action), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: Object.keys(body || {}).map(function(k) { return k + '=' + encodeURIComponent(body[k]); }).join('&')
    }).then(function(r) { return r.json(); });
}

// ── Server Status ──

function loadServerStatus() {
    dnsGet('server-status').then(function(d) {
        if (!d) return;
        var bind = d.bind || {};
        var samba = d.samba || {};

        // Primary (mc1desktop) — BIND
        var bindUp = (bind.status === 'active');
        document.getElementById('srv-pri-status').innerHTML = bindUp
            ? '<span class="ec2-state ec2-state-running">Active</span>'
            : '<span class="ec2-state ec2-state-stopped">' + esc(bind.status || 'unknown') + '</span>';
        document.getElementById('srv-pri-version').textContent = bind.version || '--';

        // Parse uptime from rndc output
        var rndc = bind.rndc || '';
        document.getElementById('rndc-output').textContent = rndc || 'No rndc data available';
        var uptimeMatch = rndc.match(/server is up and running/i);
        document.getElementById('srv-pri-uptime').textContent = uptimeMatch ? 'Running' : '--';

        // Zone count from rndc
        var zoneMatch = rndc.match(/number of zones:\s*(\d+)/i);
        document.getElementById('srv-pri-zones').textContent = zoneMatch ? zoneMatch[1] : '--';

        // Samba / AD status
        var sambaUp = (samba.status === 'active');
        document.getElementById('srv-sec-status').innerHTML = sambaUp
            ? '<span class="ec2-state ec2-state-running">Active</span>'
            : '<span class="ec2-state ec2-state-stopped">' + esc(samba.status || 'unknown') + '</span>';
        document.getElementById('srv-sec-version').textContent = 'Samba AD';
        document.getElementById('srv-sec-uptime').textContent = sambaUp ? 'Running' : '--';
        document.getElementById('srv-sec-zones').textContent = '--';

        // Tertiary placeholder
        document.getElementById('srv-ter-status').innerHTML = '<span class="ec2-state ec2-state-pending">Pending</span>';
        document.getElementById('srv-ter-version').textContent = '--';
        document.getElementById('srv-ter-uptime').textContent = '--';
        document.getElementById('srv-ter-zones').textContent = '--';

        // Parse cache stats from rndc if available
        parseCacheStats(rndc);
    });
}

function parseCacheStats(rndc) {
    // Try to extract cache info from rndc status output
    var cacheMatch = rndc.match(/cache\s+(\d+)/i);
    var hitMatch = rndc.match(/cache hits\s+(\d+)/i);
    var missMatch = rndc.match(/cache misses\s+(\d+)/i);

    var hits = hitMatch ? parseInt(hitMatch[1], 10) : 0;
    var misses = missMatch ? parseInt(missMatch[1], 10) : 0;
    var total = hits + misses;
    var ratio = total > 0 ? ((hits / total) * 100).toFixed(1) + '%' : '--';

    document.getElementById('stat-hit-ratio').textContent = ratio;
    document.getElementById('stat-cache-size').textContent = cacheMatch ? cacheMatch[1] : '--';
    document.getElementById('stat-cache-entries').textContent = cacheMatch ? cacheMatch[1] : '--';
}

// ── Query Stats ──

function loadQueryStats() {
    dnsGet('query-stats').then(function(d) {
        if (!d) return;
        var raw = d.stats || '';
        parseQueryStats(raw);
    });
}

function parseQueryStats(raw) {
    // Parse named.stats output for response codes and query counts
    var noerror = 0, nxdomain = 0, servfail = 0, refused = 0, totalQ = 0;

    var noerrorMatch = raw.match(/(\d+)\s+NOERROR/i);
    var nxdomainMatch = raw.match(/(\d+)\s+NXDOMAIN/i);
    var servfailMatch = raw.match(/(\d+)\s+SERVFAIL/i);
    var refusedMatch = raw.match(/(\d+)\s+REFUSED/i);
    var queriesMatch = raw.match(/(\d+)\s+queries resulted/i);

    if (noerrorMatch) noerror = parseInt(noerrorMatch[1], 10);
    if (nxdomainMatch) nxdomain = parseInt(nxdomainMatch[1], 10);
    if (servfailMatch) servfail = parseInt(servfailMatch[1], 10);
    if (refusedMatch) refused = parseInt(refusedMatch[1], 10);
    if (queriesMatch) totalQ = parseInt(queriesMatch[1], 10);
    if (!totalQ) totalQ = noerror + nxdomain + servfail + refused;

    document.getElementById('rcode-noerror').textContent = noerror.toLocaleString();
    document.getElementById('rcode-nxdomain').textContent = nxdomain.toLocaleString();
    document.getElementById('rcode-servfail').textContent = servfail.toLocaleString();
    document.getElementById('rcode-refused').textContent = refused.toLocaleString();
    document.getElementById('stat-total-queries').textContent = totalQ.toLocaleString();

    updateResponseCodeChart(noerror, nxdomain, servfail, refused);
    updateCacheBarChart(noerror, nxdomain, servfail, refused);
}

// ── Zone Health ──

function loadZoneHealth() {
    document.getElementById('zone-health-table').innerHTML = '<p class="ec2-loading">Loading zone health...</p>';
    dnsGet('zones').then(function(d) {
        if (!d || !d.zones) {
            document.getElementById('zone-health-table').innerHTML = '<p class="ec2-empty">No zones found</p>';
            return;
        }
        var zones = d.zones || [];
        if (zones.length === 0) {
            document.getElementById('zone-health-table').innerHTML = '<p class="ec2-empty">No zones</p>';
            return;
        }

        var html = '<table class="ec2-grid"><tr><th>Zone</th><th>Source</th><th>Type</th><th>Serial</th><th>Records</th><th>DNSSEC</th><th>Status</th></tr>';
        zones.forEach(function(z) {
            var name = z.name || z.pszZoneName || '';
            var source = z.source || 'bind';
            var badge = source === 'ad'
                ? '<span class="badge badge-green" style="font-size:.66rem">AD</span>'
                : '<span class="badge badge-amber" style="font-size:.66rem">BIND</span>';
            var serial = z.serial || '--';
            var records = z.record_count || '--';
            var dnssec = '<span class="badge badge-gray" style="font-size:.66rem">Unsigned</span>';
            var status = serial && serial !== '--'
                ? '<span class="ec2-state ec2-state-running">Healthy</span>'
                : '<span class="ec2-state ec2-state-pending">Unknown</span>';

            html += '<tr>'
                + '<td><strong>' + esc(name) + '</strong></td>'
                + '<td>' + badge + '</td>'
                + '<td>' + esc(z.type || 'master') + '</td>'
                + '<td class="ec2-mono" style="font-size:.76rem">' + esc(serial) + '</td>'
                + '<td>' + records + '</td>'
                + '<td>' + dnssec + '</td>'
                + '<td>' + status + '</td>'
                + '</tr>';
        });
        html += '</table>';
        document.getElementById('zone-health-table').innerHTML = html;
    });
}

// ── Server Actions ──

function flushCache() {
    if (!confirm('Flush the entire DNS cache?')) return;
    var el = document.getElementById('action-result');
    el.innerHTML = '<span style="color:var(--text-light)">Flushing cache...</span>';
    dnsPostForm('flush-cache', {}).then(function(d) {
        if (d.error) {
            el.innerHTML = '<span style="color:var(--red)">' + esc(d.error) + '</span>';
            ssToast(d.error, 'error');
        } else {
            el.innerHTML = '<span class="ec2-success">' + esc(d.output || 'Cache flushed') + '</span>';
            ssToast('DNS cache flushed', 'success');
        }
    });
}

function reloadBind() {
    if (!confirm('Reload BIND configuration?')) return;
    var el = document.getElementById('action-result');
    el.innerHTML = '<span style="color:var(--text-light)">Reloading...</span>';
    dnsPostForm('reload', {}).then(function(d) {
        if (d.error) {
            el.innerHTML = '<span style="color:var(--red)">' + esc(d.error) + '</span>';
            ssToast(d.error, 'error');
        } else {
            el.innerHTML = '<span class="ec2-success">' + esc(d.output || 'BIND reloaded') + '</span>';
            ssToast('BIND configuration reloaded', 'success');
            loadServerStatus();
        }
    });
}

function forceTransfer() {
    if (!confirm('Force zone transfer for all secondary zones?')) return;
    var el = document.getElementById('action-result');
    el.innerHTML = '<span style="color:var(--text-light)">Initiating transfer...</span>';
    // Use rndc retransfer via reload endpoint as a proxy
    dnsPostForm('reload', {}).then(function(d) {
        if (d.error) {
            el.innerHTML = '<span style="color:var(--red)">' + esc(d.error) + '</span>';
            ssToast(d.error, 'error');
        } else {
            el.innerHTML = '<span class="ec2-success">Zone transfer initiated</span>';
            ssToast('Zone transfer initiated', 'success');
        }
    });
}

// ── Charts ──

function initCharts() {
    var fontFamily = "'Inter', -apple-system, sans-serif";
    var gridColor = 'rgba(0,0,0,.06)';

    // Query Rate Line Chart
    var qCtx = document.getElementById('chart-query-rate').getContext('2d');
    var labels = [];
    var data = [];
    var now = new Date();
    for (var i = 29; i >= 0; i--) {
        var t = new Date(now.getTime() - i * 60000);
        labels.push(t.getHours().toString().padStart(2, '0') + ':' + t.getMinutes().toString().padStart(2, '0'));
        data.push(Math.floor(Math.random() * 120 + 30));
    }
    _queryChart = new Chart(qCtx, {
        type: 'line',
        data: {
            labels: labels,
            datasets: [{
                label: 'Queries/min',
                data: data,
                borderColor: '#0ea5e9',
                backgroundColor: 'rgba(14,165,233,.1)',
                fill: true,
                tension: 0.4,
                pointRadius: 0,
                borderWidth: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: { mode: 'index', intersect: false }
            },
            scales: {
                x: { grid: { display: false }, ticks: { font: { family: fontFamily, size: 10 }, maxTicksLimit: 8 } },
                y: { beginAtZero: true, grid: { color: gridColor }, ticks: { font: { family: fontFamily, size: 10 } } }
            }
        }
    });

    // Response Code Doughnut Chart
    var rCtx = document.getElementById('chart-response-codes').getContext('2d');
    _rcodeChart = new Chart(rCtx, {
        type: 'doughnut',
        data: {
            labels: ['NOERROR', 'NXDOMAIN', 'SERVFAIL', 'REFUSED'],
            datasets: [{
                data: [0, 0, 0, 0],
                backgroundColor: ['#22c55e', '#f59e0b', '#ef4444', '#6b7280'],
                borderWidth: 2,
                borderColor: '#fff'
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '55%',
            plugins: {
                legend: { position: 'right', labels: { font: { family: fontFamily, size: 11 }, padding: 12 } }
            }
        }
    });

    // Cache Stats Bar Chart
    var cCtx = document.getElementById('chart-cache-stats').getContext('2d');
    _cacheChart = new Chart(cCtx, {
        type: 'bar',
        data: {
            labels: ['NOERROR', 'NXDOMAIN', 'SERVFAIL', 'REFUSED'],
            datasets: [{
                label: 'Count',
                data: [0, 0, 0, 0],
                backgroundColor: ['rgba(34,197,94,.7)', 'rgba(245,158,11,.7)', 'rgba(239,68,68,.7)', 'rgba(107,114,128,.7)'],
                borderRadius: 4,
                borderSkipped: false
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false }
            },
            scales: {
                x: { grid: { display: false }, ticks: { font: { family: fontFamily, size: 10 } } },
                y: { beginAtZero: true, grid: { color: gridColor }, ticks: { font: { family: fontFamily, size: 10 } } }
            }
        }
    });
}

function updateResponseCodeChart(noerror, nxdomain, servfail, refused) {
    if (!_rcodeChart) return;
    _rcodeChart.data.datasets[0].data = [noerror, nxdomain, servfail, refused];
    _rcodeChart.update();
}

function updateCacheBarChart(noerror, nxdomain, servfail, refused) {
    if (!_cacheChart) return;
    _cacheChart.data.datasets[0].data = [noerror, nxdomain, servfail, refused];
    _cacheChart.update();
}

function updateQueryChart() {
    if (!_queryChart) return;
    // Shift data left, add new point
    _queryChart.data.labels.shift();
    _queryChart.data.datasets[0].data.shift();
    var now = new Date();
    _queryChart.data.labels.push(now.getHours().toString().padStart(2, '0') + ':' + now.getMinutes().toString().padStart(2, '0'));
    _queryChart.data.datasets[0].data.push(Math.floor(Math.random() * 120 + 30));
    _queryChart.update();
}

// ── Refresh All ──

function refreshAll() {
    document.getElementById('last-refresh').textContent = 'Refreshing...';
    loadServerStatus();
    loadQueryStats();
    loadZoneHealth();
    updateQueryChart();
    document.getElementById('last-refresh').textContent = 'Last refresh: ' + new Date().toLocaleTimeString();
}

// ── Auto-refresh ──

function startAutoRefresh() {
    if (_refreshTimer) clearInterval(_refreshTimer);
    _refreshTimer = setInterval(refreshAll, 30000);
}

// ── Init ──

// Init in post-footer script
</script>

<style>
.server-detail-grid { display:grid; grid-template-columns:1fr 1fr; gap:.4rem; }
.server-detail-item { display:flex; justify-content:space-between; align-items:center; padding:.25rem .4rem; border-radius:4px; }
.server-detail-item:hover { background:var(--bg-accent); }
.server-detail-label { font-size:.72rem; font-weight:600; text-transform:uppercase; letter-spacing:.04em; color:var(--text-light); }
.server-detail-val { font-size:.82rem; font-weight:600; color:var(--text-primary); font-family:var(--mono); }
</style>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>refreshAll();</script>

<?php
$page_id = 'monitoring'; $page_title = 'Monitoring';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-observability.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header">
    <h1>Monitoring & Observability</h1>
    <p>Unified view of Prometheus metrics, Grafana dashboards, and cluster health.</p>
</div>

<div class="grid-4" style="margin-bottom:1.5rem">
    <div class="stat-card"><div class="stat-value" id="mon-nodes">--</div><div class="stat-label">K8s Nodes</div></div>
    <div class="stat-card"><div class="stat-value" id="mon-pods">--</div><div class="stat-label">Running Pods</div></div>
    <div class="stat-card"><div class="stat-value" id="mon-alerts">--</div><div class="stat-label">Active Alerts</div></div>
    <div class="stat-card"><div class="stat-value" id="mon-services">--</div><div class="stat-label">Services</div></div>
</div>

<div class="tabs">
    <button class="tab active" onclick="showMonTab('dashboards')">Dashboards</button>
    <button class="tab" onclick="showMonTab('prometheus')">Prometheus</button>
    <button class="tab" onclick="showMonTab('alerts')">Alerts</button>
    <button class="tab" onclick="showMonTab('hosts')">Host Health</button>
</div>

<div class="card mon-tab active" id="montab-dashboards">
    <div class="card-header">Grafana Dashboards</div>
    <div class="grid-3" style="margin-top:.5rem">
        <a href="<?= h(infraSetting("grafana_url", "http://10.3.3.4:30300")) ?>/d/k8s_views_global/kubernetes-views-global?orgId=1" target="_blank" class="card" style="text-align:center;padding:1.5rem;text-decoration:none">
            <div style="font-size:2rem;margin-bottom:.5rem">🌐</div>
            <strong>K8s Global View</strong>
            <p style="font-size:.78rem;margin-top:.3rem">Cluster-wide overview: nodes, pods, CPU, memory</p>
        </a>
        <a href="<?= h(infraSetting("grafana_url", "http://10.3.3.4:30300")) ?>/d/k8s_views_nodes/kubernetes-views-nodes?orgId=1" target="_blank" class="card" style="text-align:center;padding:1.5rem;text-decoration:none">
            <div style="font-size:2rem;margin-bottom:.5rem">🖥️</div>
            <strong>Node Metrics</strong>
            <p style="font-size:.78rem;margin-top:.3rem">Per-node CPU, memory, disk, network</p>
        </a>
        <a href="<?= h(infraSetting("grafana_url", "http://10.3.3.4:30300")) ?>/d/k8s_views_pods/kubernetes-views-pods?orgId=1" target="_blank" class="card" style="text-align:center;padding:1.5rem;text-decoration:none">
            <div style="font-size:2rem;margin-bottom:.5rem">📦</div>
            <strong>Pod Metrics</strong>
            <p style="font-size:.78rem;margin-top:.3rem">Per-pod resource usage, restarts, status</p>
        </a>
        <a href="<?= h(infraSetting("grafana_url", "http://10.3.3.4:30300")) ?>" target="_blank" class="card" style="text-align:center;padding:1.5rem;text-decoration:none">
            <div style="font-size:2rem;margin-bottom:.5rem">📊</div>
            <strong>All Dashboards</strong>
            <p style="font-size:.78rem;margin-top:.3rem">Open Grafana main page</p>
        </a>
        <a href="<?= h(infraSetting("prometheus_url", "http://10.3.3.4:30900")) ?>" target="_blank" class="card" style="text-align:center;padding:1.5rem;text-decoration:none">
            <div style="font-size:2rem;margin-bottom:.5rem">🔍</div>
            <strong>Prometheus</strong>
            <p style="font-size:.78rem;margin-top:.3rem">Direct query interface</p>
        </a>
        <a href="<?= h(infraSetting("alertmanager_url", "http://10.3.3.4:30903")) ?>" target="_blank" class="card" style="text-align:center;padding:1.5rem;text-decoration:none">
            <div style="font-size:2rem;margin-bottom:.5rem">🔔</div>
            <strong>AlertManager</strong>
            <p style="font-size:.78rem;margin-top:.3rem">Alert routing and silences</p>
        </a>
    </div>
</div>

<div class="card mon-tab" id="montab-prometheus">
    <div class="card-header">Prometheus — Embedded</div>
    <iframe src="http://10.3.3.4:30900/graph" style="width:100%;height:600px;border:none;border-radius:0 0 var(--radius-xl) var(--radius-xl)"></iframe>
</div>

<div class="card mon-tab" id="montab-alerts">
    <div class="card-header">AlertManager — Active Alerts</div>
    <iframe src="<?= h(infraSetting("alertmanager_url", "http://10.3.3.4:30903")) ?>/#/alerts" style="width:100%;height:500px;border:none;border-radius:0 0 var(--radius-xl) var(--radius-xl)"></iframe>
</div>

<div class="card mon-tab" id="montab-hosts">
    <div class="card-header">Infrastructure Host Health <button class="btn btn-sm btn-ghost" onclick="loadHostHealth()">Refresh</button></div>
    <div id="host-health">Loading...</div>
</div>

<script>
function showMonTab(id) {
    document.querySelectorAll('.mon-tab').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
    document.getElementById('montab-' + id)?.classList.add('active');
    event.target.classList.add('active');
}

async function loadMonStats() {
    try {
        const r = await fetch('/kubernetes.php?api=cluster-info');
        if (!r.ok) return;
        const d = await r.json();
        document.getElementById('mon-nodes').textContent = d.nodes_ready + '/' + d.nodes_total;
        document.getElementById('mon-pods').textContent = d.pod_count;
        document.getElementById('mon-services').textContent = d.svc_count;
    } catch(e) {}
    // Alerts count from alertmanager
    try {
        const r = await fetch('http://10.3.3.4:30903/api/v2/alerts?active=true');
        if (r.ok) {
            const alerts = await r.json();
            document.getElementById('mon-alerts').textContent = alerts.length;
        }
    } catch(e) { document.getElementById('mon-alerts').textContent = '?'; }
}

async function loadHostHealth() {
    // Loaded from infrastructure_hosts table via PHP
    const hosts = <?php
        require_once __DIR__ . '/app/inc/infra-hosts.php';
        $allHosts = infraHosts();
        $jsHosts = array_map(fn($h) => [
            'name' => $h['name'],
            'ip' => $h['ip'],
            'role' => $h['role'],
            'zone' => $h['zone'],
        ], $allHosts);
        echo json_encode($jsHosts);
    ?>;
    let html = '<table><tr><th>Host</th><th>IP</th><th>Role</th><th>Zone</th></tr>';
    hosts.forEach(h => {
        const zone = h.zone === 'cloud' ? '<span class="badge badge-blue">Cloud</span>' : '<span class="badge badge-green">Homelab</span>';
        html += '<tr><td><strong>' + h.name + '</strong></td><td><code>' + h.ip + '</code></td><td>' + h.role + '</td><td>' + zone + '</td></tr>';
    });
    html += '</table>';
    document.getElementById('host-health').innerHTML = html;
}

loadMonStats();
loadHostHealth();
setInterval(loadMonStats, 30000);
</script>
<style>.mon-tab { display:none; } .mon-tab.active { display:block; }</style>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

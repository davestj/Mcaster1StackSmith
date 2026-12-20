<?php
$page_id = 'networking'; $page_title = 'VPC & Subnets';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-networking.php'; ?>
<main class="ec2-main" style="padding:1rem">
<?php
// Get network interfaces from mc1desktop
$ifaces = [];
$raw = shell_exec("ip -j addr show 2>/dev/null");
if ($raw) $ifaces = json_decode($raw, true) ?: [];

// Define VPC/subnet layout
$vpcs = [
    ['name'=>'Default LAN','cidr'=>'10.3.2.0/23','gateway'=>'10.3.3.1','vlan'=>'—','router'=>'BTHL Dream Router 7','zone'=>'private',
     'purpose'=>'Servers, VMs, workstations, infrastructure','hosts'=>'mc1desktop, mc1-kvm-1, gitlocal, SPIRITWALKER, K8s cluster, builders'],
    ['name'=>'BTHLSecOps (VPC-2)','cidr'=>'10.33.1.0/24','gateway'=>'10.33.1.1','vlan'=>'VLAN 2','router'=>'BTHL Dream Router 7','zone'=>'private',
     'purpose'=>'Kubernetes cluster network (legacy — migrated to Default LAN)','hosts'=>'brvlan2 bridge on mc1desktop'],
    ['name'=>'BTHLCloud (VLAN 4)','cidr'=>'10.5.4.0/23','gateway'=>'10.5.5.1','vlan'=>'VLAN 4','router'=>'BTHL Dream Router 7','zone'=>'private',
     'purpose'=>'BTHL cloud services, GRRCORE Hyper-V','hosts'=>'GRRCORE, dev VMs'],
    ['name'=>'KVPC','cidr'=>'10.11.25.0/24','gateway'=>'10.11.25.1','vlan'=>'KVPC','router'=>'BTHL Dream Router 7','zone'=>'private',
     'purpose'=>'K8s VPC (reserved)','hosts'=>'Reserved for future K8s expansion'],
    ['name'=>'VPC-STATIC-DEV','cidr'=>'10.123.33.0/24','gateway'=>'10.123.33.1','vlan'=>'DEV','router'=>'BTHL Dream Router 7','zone'=>'private',
     'purpose'=>'Development static assignments','hosts'=>'Dev namespaces'],
    ['name'=>'OVH US-West','cidr'=>'15.204.91.208/32','gateway'=>'—','vlan'=>'—','router'=>'OVH','zone'=>'public',
     'purpose'=>'Production: 20+ sites, 11 Mcaster1 daemons','hosts'=>'ovh-us-west.mediacast1.ai'],
    ['name'=>'OVH US-East','cidr'=>'135.148.27.174/32','gateway'=>'—','vlan'=>'—','router'=>'OVH','zone'=>'public',
     'purpose'=>'Production: DBOpsMan, Ollama, Prometheus','hosts'=>'ovh-us-east.mediacast1.ai'],
];
?>
<div class="page-header">
    <h1>VPC & Subnets</h1>
    <p>Network topology across private lab and public cloud — <?= count($vpcs) ?> networks</p>
</div>

<div class="grid-4" style="margin-bottom:1.5rem">
    <div class="stat-card"><div class="stat-value"><?= count(array_filter($vpcs, fn($v)=>$v['zone']==='private')) ?></div><div class="stat-label">Private Networks</div></div>
    <div class="stat-card"><div class="stat-value"><?= count(array_filter($vpcs, fn($v)=>$v['zone']==='public')) ?></div><div class="stat-label">Public Networks</div></div>
    <div class="stat-card"><div class="stat-value"><?= count($ifaces) ?></div><div class="stat-label">Local Interfaces</div></div>
    <div class="stat-card"><div class="stat-value">10.3.3.179</div><div class="stat-label" style="font-size:.68rem">Primary Gateway</div></div>
</div>

<div class="tabs">
    <button class="tab active" onclick="showNetTab('vpcs')">VPCs & Subnets</button>
    <button class="tab" onclick="showNetTab('interfaces')">Local Interfaces</button>
    <button class="tab" onclick="showNetTab('routes')">Routing</button>
</div>

<div class="card net-tab active" id="nettab-vpcs">
    <div class="card-header">Network Topology</div>
    <h3 style="margin:.8rem 0 .5rem;color:var(--dnas-green)">Private Lab Networks</h3>
    <table>
        <tr><th>VPC Name</th><th>CIDR</th><th>Gateway</th><th>VLAN</th><th>Purpose</th><th>Key Hosts</th></tr>
        <?php foreach ($vpcs as $v): if ($v['zone'] !== 'private') continue; ?>
        <tr>
            <td><strong><?= h($v['name']) ?></strong></td>
            <td><code><?= h($v['cidr']) ?></code></td>
            <td><code><?= h($v['gateway']) ?></code></td>
            <td><?= h($v['vlan']) ?></td>
            <td style="font-size:.78rem"><?= h($v['purpose']) ?></td>
            <td style="font-size:.75rem;color:var(--text-secondary)"><?= h($v['hosts']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>

    <h3 style="margin:1.5rem 0 .5rem;color:var(--professional-blue)">Public Cloud Networks</h3>
    <table>
        <tr><th>Network</th><th>IP / CIDR</th><th>Provider</th><th>Purpose</th><th>Hosts</th></tr>
        <?php foreach ($vpcs as $v): if ($v['zone'] !== 'public') continue; ?>
        <tr>
            <td><strong><?= h($v['name']) ?></strong></td>
            <td><code><?= h($v['cidr']) ?></code></td>
            <td><span class="badge badge-blue"><?= h($v['router']) ?></span></td>
            <td style="font-size:.78rem"><?= h($v['purpose']) ?></td>
            <td style="font-size:.75rem"><?= h($v['hosts']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</div>

<div class="card net-tab" id="nettab-interfaces">
    <div class="card-header">mc1desktop Network Interfaces</div>
    <table>
        <tr><th>Interface</th><th>State</th><th>IP Address</th><th>MAC</th></tr>
        <?php foreach ($ifaces as $iface):
            $addrs = [];
            foreach (($iface['addr_info'] ?? []) as $a) {
                if (($a['family'] ?? '') === 'inet') $addrs[] = $a['local'] . '/' . ($a['prefixlen'] ?? '');
            }
        ?>
        <tr>
            <td><strong><?= h($iface['ifname'] ?? '') ?></strong></td>
            <td><span class="badge <?= ($iface['operstate'] ?? '') === 'UP' ? 'badge-green' : 'badge-red' ?>"><?= h($iface['operstate'] ?? '?') ?></span></td>
            <td><code><?= h(implode(', ', $addrs) ?: '—') ?></code></td>
            <td style="font-size:.75rem"><code><?= h($iface['address'] ?? '') ?></code></td>
        </tr>
        <?php endforeach; ?>
    </table>
</div>

<div class="card net-tab" id="nettab-routes">
    <div class="card-header">Routing Table</div>
    <pre style="padding:.8rem;font-size:.78rem;background:var(--bg-accent);border-radius:8px;line-height:1.6;max-height:400px;overflow:auto"><?= htmlspecialchars(shell_exec("ip route 2>/dev/null") ?? '') ?></pre>
</div>

<script>
function showNetTab(id) {
    document.querySelectorAll('.net-tab').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
    document.getElementById('nettab-' + id)?.classList.add('active');
    event.target.classList.add('active');
}
</script>
<style>.net-tab { display:none; } .net-tab.active { display:block; }</style>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

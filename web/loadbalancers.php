<?php
$page_id = 'loadbalancers'; $page_title = 'Load Balancers';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . "/app/inc/infra-hosts.php";
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">
<?php
// Get MetalLB services from K8s
$kubeconfig = '/etc/kubernetes-mcaster1k8.yaml';
$svcs = [];
$raw = shell_exec("KUBECONFIG=" . escapeshellarg($kubeconfig) . " /usr/bin/kubectl get svc -A -o json 2>/dev/null");
if ($raw) {
    $data = json_decode($raw, true);
    foreach (($data['items'] ?? []) as $s) {
        $type = $s['spec']['type'] ?? '';
        if ($type === 'LoadBalancer' || $type === 'NodePort') {
            $ports = array_map(fn($p) => $p['port'] . ($p['nodePort'] ?? '' ? ':' . $p['nodePort'] : '') . '/' . ($p['protocol'] ?? 'TCP'), $s['spec']['ports'] ?? []);
            $extIp = ($s['status']['loadBalancer']['ingress'][0]['ip'] ?? '') ?: ($type === 'NodePort' ? infraSetting('k8s_nodeport_ip', '10.3.3.4') : '');
            $svcs[] = [
                'name' => $s['metadata']['name'],
                'namespace' => $s['metadata']['namespace'],
                'type' => $type,
                'clusterIp' => $s['spec']['clusterIP'] ?? '',
                'externalIp' => $extIp,
                'ports' => implode(', ', $ports),
            ];
        }
    }
}
?>
<div class="page-header">
    <h1>Load Balancers</h1>
    <p>MetalLB L2 load balancers + NodePort services — <?= count($svcs) ?> exposed endpoints</p>
</div>

<div class="grid-4" style="margin-bottom:1.5rem">
    <div class="stat-card"><div class="stat-value"><?= count(array_filter($svcs, fn($s) => $s['type'] === 'LoadBalancer')) ?></div><div class="stat-label">LoadBalancer</div></div>
    <div class="stat-card"><div class="stat-value"><?= count(array_filter($svcs, fn($s) => $s['type'] === 'NodePort')) ?></div><div class="stat-label">NodePort</div></div>
    <div class="stat-card"><div class="stat-value"><?= h(infraSetting('metallb_pool', '10.3.3.200-250')) ?></div><div class="stat-label" style="font-size:.68rem">MetalLB Pool</div></div>
    <div class="stat-card"><div class="stat-value">L2</div><div class="stat-label">MetalLB Mode</div></div>
</div>

<div class="card">
    <div class="card-header">Exposed Services</div>
    <table>
        <tr><th>Service</th><th>Namespace</th><th>Type</th><th>Cluster IP</th><th>External IP</th><th>Ports</th><th>Access</th></tr>
        <?php foreach ($svcs as $s): ?>
        <tr>
            <td><strong><?= h($s['name']) ?></strong></td>
            <td><code><?= h($s['namespace']) ?></code></td>
            <td><span class="badge <?= $s['type'] === 'LoadBalancer' ? 'badge-green' : 'badge-blue' ?>"><?= h($s['type']) ?></span></td>
            <td><code><?= h($s['clusterIp']) ?></code></td>
            <td><code><?= h($s['externalIp']) ?></code></td>
            <td><code><?= h($s['ports']) ?></code></td>
            <td><?php
                $port = '';
                if ($s['type'] === 'LoadBalancer' && $s['externalIp']) {
                    $p = explode('/', explode(':', $s['ports'])[0])[0];
                    $port = $s['externalIp'] . ':' . $p;
                } elseif ($s['type'] === 'NodePort') {
                    $parts = explode(':', $s['ports']);
                    if (isset($parts[1])) $port = $s['externalIp'] . ':' . explode('/', $parts[1])[0];
                }
                if ($port): ?><a href="http://<?= h($port) ?>" target="_blank"><?= h($port) ?></a><?php else: ?>—<?php endif;
            ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</div>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

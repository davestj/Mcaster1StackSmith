<?php
$page_id = 'networks'; $page_title = 'Networks';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

/* ── POST handler ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    switch ($action) {
        case 'create_network':
            $name = trim($_POST['name'] ?? '');
            $driver = in_array($_POST['driver'] ?? '', ['bridge', 'macvlan']) ? $_POST['driver'] : 'bridge';
            if ($name !== '') {
                $cmd = "podman network create --driver " . escapeshellarg($driver);
                $subnet = trim($_POST['subnet'] ?? '');
                $gateway = trim($_POST['gateway'] ?? '');
                if ($subnet !== '') $cmd .= " --subnet " . escapeshellarg($subnet);
                if ($gateway !== '') $cmd .= " --gateway " . escapeshellarg($gateway);
                $cmd .= " " . escapeshellarg($name) . " 2>&1";
                $out = shell_exec($cmd);
            }
            break;
        case 'delete_network':
            $name = trim($_POST['name'] ?? '');
            if ($name !== '') {
                shell_exec("podman network rm " . escapeshellarg($name) . " 2>&1");
            }
            break;
    }
    header('Location: /networks.php');
    return;
}

/* ── Data ── */
$kc = '/etc/kubernetes-mcaster1k8.yaml';
$podmanNets = json_decode(shell_exec("podman network ls --format json 2>/dev/null") ?: '[]', true) ?: [];
$k8sNetPol = json_decode(shell_exec("KUBECONFIG=$kc /usr/bin/kubectl get networkpolicies -A -o json 2>/dev/null") ?: '{"items":[]}', true);
$k8sPolicies = $k8sNetPol['items'] ?? [];

$bridgeCount = 0;
foreach ($podmanNets as $n) {
    if (($n['driver'] ?? '') === 'bridge') $bridgeCount++;
}
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-cicd.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header"><h1>Networks</h1><p>Podman network management + Kubernetes network policies</p></div>

<div class="grid-4" style="margin-bottom:1rem">
<div class="stat-card"><div class="stat-value"><?= count($podmanNets) ?></div><div class="stat-label">Podman Networks</div></div>
<div class="stat-card"><div class="stat-value"><?= count($k8sPolicies) ?></div><div class="stat-label">K8s Network Policies</div></div>
<div class="stat-card"><div class="stat-value"><?= $bridgeCount ?></div><div class="stat-label">Bridge Networks</div></div>
<div class="stat-card"><div class="stat-value">podman0</div><div class="stat-label">Default Bridge</div></div>
</div>

<div class="tabs">
<button class="tab active" data-t="podman">Podman Networks</button>
<button class="tab" data-t="k8s">K8s Network Policies</button>
</div>

<!-- Podman Networks -->
<div class="tab-content active" id="t-podman">

<div class="card" style="margin-bottom:1rem">
<div class="card-header">Create Network</div>
<form method="post" style="padding:.8rem">
<input type="hidden" name="action" value="create_network">
<div class="grid-4" style="gap:.8rem;align-items:flex-end">
<div><label style="font-size:.78rem;color:var(--text-secondary)">Name</label><input name="name" required placeholder="my-network" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Driver</label><select name="driver" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"><option value="bridge">bridge</option><option value="macvlan">macvlan</option></select></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Subnet (optional)</label><input name="subnet" placeholder="10.89.0.0/24" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Gateway (optional)</label><input name="gateway" placeholder="10.89.0.1" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
</div>
<button type="submit" class="btn btn-primary btn-sm" style="margin-top:.8rem">Create Network</button>
</form>
</div>

<div class="card">
<div class="card-header">Podman Networks <span style="color:var(--text-secondary);font-weight:400;font-size:.82rem">(<?= count($podmanNets) ?>)</span></div>
<?php if (empty($podmanNets)): ?>
<p style="padding:1.5rem;text-align:center;color:var(--text-secondary)">No Podman networks found.</p>
<?php else: ?>
<table>
<tr><th>Name</th><th>Driver</th><th>Subnet</th><th>Gateway</th><th>Scope</th><th>Created</th><th>Actions</th></tr>
<?php foreach ($podmanNets as $n):
    $name = $n['name'] ?? $n['Name'] ?? '';
    $driver = $n['driver'] ?? $n['Driver'] ?? '';
    $subnets = $n['subnets'] ?? $n['Subnets'] ?? [];
    $subnet = '';
    $gateway = '';
    if (!empty($subnets) && is_array($subnets)) {
        $subnet = $subnets[0]['subnet'] ?? $subnets[0]['Subnet'] ?? '';
        $gateway = $subnets[0]['gateway'] ?? $subnets[0]['Gateway'] ?? '';
    }
    // Also handle IPAM-style format
    if ($subnet === '' && isset($n['plugins'])) {
        foreach ($n['plugins'] as $plug) {
            if (isset($plug['ipam']['ranges'])) {
                foreach ($plug['ipam']['ranges'] as $range) {
                    foreach ($range as $r) {
                        if (isset($r['subnet'])) $subnet = $r['subnet'];
                        if (isset($r['gateway'])) $gateway = $r['gateway'];
                    }
                }
            }
        }
    }
    $created = $n['created'] ?? '';
    if ($created) {
        $ts = strtotime($created);
        $created = $ts ? date('Y-m-d H:i', $ts) : $created;
    }
    $isDefault = ($name === 'podman');
?>
<tr>
    <td><strong><?= h($name) ?></strong><?php if ($isDefault): ?> <span class="badge badge-blue">default</span><?php endif; ?></td>
    <td><?= h($driver) ?></td>
    <td><code style="font-size:.78rem"><?= h($subnet ?: '-') ?></code></td>
    <td><code style="font-size:.78rem"><?= h($gateway ?: '-') ?></code></td>
    <td><?= h($n['network_interface'] ?? 'local') ?></td>
    <td style="font-size:.78rem"><?= h($created) ?></td>
    <td>
        <?php if (!$isDefault): ?>
        <form method="post" style="display:inline" onsubmit="return confirm('Remove network <?= h($name) ?>?')">
            <input type="hidden" name="action" value="delete_network">
            <input type="hidden" name="name" value="<?= h($name) ?>">
            <button type="submit" class="btn btn-xs" style="color:var(--red)">Remove</button>
        </form>
        <?php else: ?>
        <span style="font-size:.75rem;color:var(--text-secondary)">system</span>
        <?php endif; ?>
    </td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>
</div>

<!-- K8s Network Policies -->
<div class="tab-content" id="t-k8s">
<div class="card">
<div class="card-header">Kubernetes Network Policies <span style="color:var(--text-secondary);font-weight:400;font-size:.82rem">(<?= count($k8sPolicies) ?>) — read-only</span></div>
<?php if (empty($k8sPolicies)): ?>
<p style="padding:1.5rem;text-align:center;color:var(--text-secondary)">No Kubernetes network policies found. Network policies are managed via YAML manifests.</p>
<?php else: ?>
<table>
<tr><th>Name</th><th>Namespace</th><th>Pod Selector</th><th>Ingress Rules</th><th>Egress Rules</th></tr>
<?php foreach ($k8sPolicies as $pol):
    $meta = $pol['metadata'] ?? [];
    $spec = $pol['spec'] ?? [];
    $podSel = $spec['podSelector'] ?? [];
    $podSelLabels = $podSel['matchLabels'] ?? [];
    $podSelStr = empty($podSelLabels) ? '(all pods)' : implode(', ', array_map(function($k, $v) { return "$k=$v"; }, array_keys($podSelLabels), $podSelLabels));
    $ingressCount = count($spec['ingress'] ?? []);
    $egressCount = count($spec['egress'] ?? []);
    $policyTypes = $spec['policyTypes'] ?? [];
?>
<tr>
    <td><strong><?= h($meta['name'] ?? '') ?></strong></td>
    <td><code><?= h($meta['namespace'] ?? '') ?></code></td>
    <td style="font-size:.78rem"><?= h($podSelStr) ?></td>
    <td><?php if (in_array('Ingress', $policyTypes) || $ingressCount > 0): ?><span class="badge badge-green"><?= $ingressCount ?> rule<?= $ingressCount !== 1 ? 's' : '' ?></span><?php else: ?><span style="color:var(--text-secondary)">-</span><?php endif; ?></td>
    <td><?php if (in_array('Egress', $policyTypes) || $egressCount > 0): ?><span class="badge badge-amber"><?= $egressCount ?> rule<?= $egressCount !== 1 ? 's' : '' ?></span><?php else: ?><span style="color:var(--text-secondary)">-</span><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
<div style="padding:.8rem;border-top:1px solid var(--border-light)">
<p style="font-size:.78rem;color:var(--text-secondary)">Network policies are read-only in StackSmith. Manage via <code>kubectl apply -f policy.yaml</code> on the cluster.</p>
</div>
</div>
</div>

<script>
document.querySelectorAll('.tab').forEach(t => t.addEventListener('click', () => {
    document.querySelectorAll('.tab').forEach(x => x.classList.remove('active'));
    document.querySelectorAll('.tab-content').forEach(x => x.classList.remove('active'));
    t.classList.add('active');
    document.getElementById('t-' + t.dataset.t).classList.add('active');
}));
</script>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

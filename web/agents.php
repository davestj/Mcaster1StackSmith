<?php
$page_id = 'agents'; $page_title = 'StackSmith Agents';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
$kc = '/etc/kubernetes-mcaster1k8.yaml';
$agent = shell_exec("KUBECONFIG=$kc /usr/bin/kubectl logs -n stacksmith deployment/stacksmith-agent --tail=20 2>/dev/null") ?? 'Agent not reachable';
$agentPod = json_decode(shell_exec("KUBECONFIG=$kc /usr/bin/kubectl get pods -n stacksmith -o json 2>/dev/null") ?: '{"items":[]}', true);
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-observability.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header"><h1>StackSmith Agents</h1><p>Distributed agents for cluster management, task execution, and metrics collection</p></div>
<div class="grid-2">
<div class="card"><div class="card-header">K8s Agent (mcaster1k8)</div>
<table>
<?php foreach (($agentPod['items'] ?? []) as $p): ?>
<tr><td>Pod</td><td><code><?= h($p['metadata']['name'] ?? '') ?></code></td></tr>
<tr><td>Node</td><td><?= h($p['spec']['nodeName'] ?? '') ?></td></tr>
<tr><td>Status</td><td><span class="badge <?= ($p['status']['phase'] ?? '')==='Running'?'badge-green':'badge-red' ?>"><?= h($p['status']['phase'] ?? '?') ?></span></td></tr>
<tr><td>IP</td><td><code><?= h($p['status']['podIP'] ?? '') ?></code></td></tr>
<?php endforeach; ?>
</table></div>
<div class="card"><div class="card-header">Agent Log (last 20 lines)</div>
<pre style="padding:.8rem;font-size:.75rem;background:var(--bg-accent);border-radius:8px;line-height:1.6;max-height:400px;overflow:auto"><?= htmlspecialchars($agent) ?></pre></div></div>
<div class="card" style="margin-top:1rem"><div class="card-header">Agent Architecture</div>
<table>
<tr><th>Deployment Mode</th><th>Status</th><th>Description</th></tr>
<tr><td><strong>K8s Internal</strong></td><td><span class="badge badge-green">Active</span></td><td>Pod in stacksmith namespace, cluster-wide RBAC</td></tr>
<tr><td><strong>Standalone (Linux)</strong></td><td><span class="badge badge-gray">Planned</span></td><td>Go binary on bare metal / VMs</td></tr>
<tr><td><strong>macOS</strong></td><td><span class="badge badge-gray">Planned</span></td><td>ARM64 + x86_64 agent</td></tr>
<tr><td><strong>Windows</strong></td><td><span class="badge badge-gray">Planned</span></td><td>Service on Hyper-V hosts</td></tr>
</table></div>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
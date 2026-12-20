<?php
$page_id = 'helm'; $page_title = 'Helm Charts';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-cicd.php'; ?>
<main class="ec2-main" style="padding:1rem">
<?php
$kc = '/etc/kubernetes-mcaster1k8.yaml';
$releases = json_decode(shell_exec("KUBECONFIG=$kc /usr/local/bin/helm list -A -o json 2>/dev/null") ?: '[]', true);
$repos = explode("\n", trim(shell_exec("KUBECONFIG=$kc /usr/local/bin/helm repo list 2>/dev/null") ?: ''));
?>
<div class="page-header"><h1>Helm Charts</h1><p>Helm release management — <?= count($releases) ?> releases deployed</p></div>
<div class="card"><div class="card-header">Deployed Releases</div>
<table><tr><th>Release</th><th>Namespace</th><th>Chart</th><th>App Version</th><th>Revision</th><th>Status</th><th>Updated</th></tr>
<?php foreach ($releases as $r): ?>
<tr><td><strong><?= h($r['name']) ?></strong></td><td><code><?= h($r['namespace']) ?></code></td><td><?= h($r['chart']) ?></td><td><?= h($r['app_version'] ?? '') ?></td><td><?= h($r['revision'] ?? '') ?></td><td><span class="badge badge-green"><?= h($r['status']) ?></span></td><td style="font-size:.78rem"><?= h($r['updated'] ?? '') ?></td></tr>
<?php endforeach; ?></table></div>
<div class="card" style="margin-top:1rem"><div class="card-header">Configured Repositories</div>
<pre style="padding:.8rem;font-size:.78rem;background:var(--bg-accent);border-radius:8px;line-height:1.6"><?php foreach ($repos as $r) echo htmlspecialchars($r) . "\n"; ?></pre></div>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
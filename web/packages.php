<?php
$page_id = 'packages'; $page_title = 'Packages';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-cicd.php'; ?>
<main class="ec2-main" style="padding:1rem">
<?php
$updates = trim(shell_exec("apt list --upgradable 2>/dev/null | grep -v Listing | wc -l") ?? '0');
$installed = trim(shell_exec("dpkg -l | grep ^ii | wc -l") ?? '0');
?>
<div class="page-header"><h1>System Packages</h1><p>APT package management — <?= h($installed) ?> installed, <?= h($updates) ?> upgradable</p></div>
<div class="grid-2">
<div class="stat-card"><div class="stat-value"><?= h($installed) ?></div><div class="stat-label">Installed</div></div>
<div class="stat-card"><div class="stat-value"><?= h($updates) ?></div><div class="stat-label">Upgradable</div></div>
</div>
<div class="card" style="margin-top:1rem"><div class="card-header">Available Updates</div>
<pre style="padding:.8rem;font-size:.78rem;background:var(--bg-accent);border-radius:8px;line-height:1.6;max-height:400px;overflow:auto"><?= htmlspecialchars(shell_exec("apt list --upgradable 2>/dev/null") ?? 'No updates') ?></pre></div>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
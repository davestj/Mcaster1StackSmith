<?php
$page_id = 'audit'; $page_title = 'Audit Trail';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
$logs = db_rows("SELECT a.*, u.username FROM audit_log a LEFT JOIN users u ON a.user_id=u.id ORDER BY a.created_at DESC LIMIT 100");
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-security.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header"><h1>Audit Trail</h1><p>All administrative actions — <?= count($logs) ?> recent entries</p></div>
<div class="card"><div class="card-header">Recent Activity</div>
<table><tr><th>Time</th><th>User</th><th>Action</th><th>Entity</th><th>Details</th><th>IP</th></tr>
<?php foreach ($logs as $l): ?>
<tr><td style="white-space:nowrap;font-size:.78rem"><?= h($l['created_at']) ?></td><td><strong><?= h($l['username'] ?? '?') ?></strong></td><td><code><?= h($l['action']) ?></code></td><td style="font-size:.78rem"><?= h(($l['entity_type'] ?? '') . '/' . ($l['entity_id'] ?? '')) ?></td><td style="font-size:.78rem;max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= h($l['details'] ?? '') ?></td><td style="font-size:.72rem"><code><?= h($l['ip_address'] ?? '') ?></code></td></tr>
<?php endforeach; ?></table></div>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
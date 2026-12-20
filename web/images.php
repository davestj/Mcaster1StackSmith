<?php
$page_id = 'images'; $page_title = 'Container Images';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">
<?php
$images = json_decode(shell_exec("curl -s --unix-socket /var/run/podman/podman.sock http://localhost/v4.0.0/libpod/images/json 2>/dev/null") ?: '[]', true);
?>
<div class="page-header"><h1>Container Images</h1><p>Local image registry — <?= count($images) ?> images</p></div>
<div class="card"><div class="card-header">Local Images</div>
<table><tr><th>Repository</th><th>Tag</th><th>Size</th><th>Created</th></tr>
<?php foreach ($images as $img):
$names = $img['RepoTags'] ?? $img['Names'] ?? [];
$name = $names ? $names[0] : '<none>';
$parts = explode(':', $name);
$repo = $parts[0] ?? $name;
$tag = $parts[1] ?? 'latest';
$size = round(($img['Size'] ?? 0) / 1048576, 1);
?>
<tr><td style="font-size:.82rem"><?= h($repo) ?></td><td><span class="badge badge-blue"><?= h($tag) ?></span></td><td><?= $size ?> MB</td><td style="font-size:.78rem"><?= date('Y-m-d', $img['Created'] ?? 0) ?></td></tr>
<?php endforeach; ?></table></div>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
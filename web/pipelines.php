<?php
$page_id = 'pipelines'; $page_title = 'CI/CD Pipelines';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-cicd.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header"><h1>CI/CD Pipelines</h1><p>Jenkins + GitLab Runner integration for build and deployment pipelines</p></div>
<div class="grid-3">
<a href="https://fedora-builder.mcaster1.local:8443" target="_blank" class="card" style="text-align:center;padding:1.5rem;text-decoration:none">
<div style="font-size:2rem;margin-bottom:.5rem">🔨</div><strong>Jenkins (Fedora)</strong><p style="font-size:.78rem;margin-top:.3rem">Fedora 42 RPM builder<br><code>fedora-builder.mcaster1.local:8443</code></p></a>
<a href="https://centos-builder.mcaster1.local:8443" target="_blank" class="card" style="text-align:center;padding:1.5rem;text-decoration:none">
<div style="font-size:2rem;margin-bottom:.5rem">🔨</div><strong>Jenkins (CentOS)</strong><p style="font-size:.78rem;margin-top:.3rem">CentOS Stream 10 RPM builder<br><code>centos-builder.mcaster1.local:8443</code></p></a>
<a href="https://git.casterclub.local" target="_blank" class="card" style="text-align:center;padding:1.5rem;text-decoration:none">
<div style="font-size:2rem;margin-bottom:.5rem">📦</div><strong>GitLab</strong><p style="font-size:.78rem;margin-top:.3rem">Git repos + CI/CD pipelines<br><code>git.casterclub.local</code></p></a>
</div>
<div class="card" style="margin-top:1rem"><div class="card-header">Pipeline Architecture</div>
<table><tr><th>Stage</th><th>Tool</th><th>Status</th></tr>
<tr><td>Source Control</td><td>GitLab (git.casterclub.local)</td><td><span class="badge badge-green">Active</span></td></tr>
<tr><td>RPM Builds</td><td>Jenkins (fedora-builder + centos-builder)</td><td><span class="badge badge-green">Active</span></td></tr>
<tr><td>Container Builds</td><td>Podman on mc1desktop</td><td><span class="badge badge-green">Active</span></td></tr>
<tr><td>Artifact Storage</td><td>MinIO s3://artifacts</td><td><span class="badge badge-green">Active</span></td></tr>
<tr><td>Helm Charts</td><td>MinIO s3://artifacts/helm</td><td><span class="badge badge-green">Active</span></td></tr>
<tr><td>K8s Deployment</td><td>Helm + kubectl</td><td><span class="badge badge-green">Active</span></td></tr>
<tr><td>GitLab K8s Runner</td><td>K8s executor in mcaster1k8</td><td><span class="badge badge-amber">Planned</span></td></tr>
</table></div>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
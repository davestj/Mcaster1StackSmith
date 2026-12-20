<?php
$page_id = 'compose'; $page_title = 'Compose Stacks';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

$composeDir = '/opt/stacksmith/compose';

/* ── POST handler ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    switch ($action) {
        case 'pod_start':
            $name = trim($_POST['name'] ?? '');
            if ($name !== '') shell_exec("podman pod start " . escapeshellarg($name) . " 2>&1");
            break;
        case 'pod_stop':
            $name = trim($_POST['name'] ?? '');
            if ($name !== '') shell_exec("podman pod stop " . escapeshellarg($name) . " 2>&1");
            break;
        case 'pod_restart':
            $name = trim($_POST['name'] ?? '');
            if ($name !== '') shell_exec("podman pod restart " . escapeshellarg($name) . " 2>&1");
            break;
        case 'pod_remove':
            $name = trim($_POST['name'] ?? '');
            if ($name !== '') shell_exec("podman pod rm -f " . escapeshellarg($name) . " 2>&1");
            break;
        case 'deploy_compose':
            $name = trim($_POST['stack_name'] ?? '');
            if (!is_dir($composeDir)) @mkdir($composeDir, 0755, true);
            $file = '';
            if (!empty($_FILES['compose_file']['tmp_name']) && is_uploaded_file($_FILES['compose_file']['tmp_name'])) {
                $file = $composeDir . '/' . basename($_FILES['compose_file']['name']);
                move_uploaded_file($_FILES['compose_file']['tmp_name'], $file);
            } elseif (!empty($_POST['compose_yaml'])) {
                $file = $composeDir . '/' . ($name ?: 'stack-' . time()) . '.yml';
                file_put_contents($file, $_POST['compose_yaml']);
            }
            if ($file && is_file($file)) {
                $cmd = "cd " . escapeshellarg(dirname($file)) . " && podman-compose -f " . escapeshellarg($file) . " up -d 2>&1";
                $deployOut = shell_exec($cmd);
            }
            break;
        case 'save_compose':
            $filePath = trim($_POST['file_path'] ?? '');
            $content = $_POST['file_content'] ?? '';
            if ($filePath !== '' && str_starts_with(realpath(dirname($filePath)) ?: '', $composeDir)) {
                file_put_contents($filePath, $content);
            }
            break;
        case 'deploy_file':
            $filePath = trim($_POST['file_path'] ?? '');
            if ($filePath !== '' && is_file($filePath)) {
                $cmd = "cd " . escapeshellarg(dirname($filePath)) . " && podman-compose -f " . escapeshellarg($filePath) . " up -d 2>&1";
                $deployOut = shell_exec($cmd);
            }
            break;
    }
    if (!isset($deployOut)) {
        header('Location: /compose.php');
        return;
    }
}

/* ── Data ── */
$pods = json_decode(shell_exec("podman pod ls --format json 2>/dev/null") ?: '[]', true) ?: [];

// Scan compose files
if (!is_dir($composeDir)) @mkdir($composeDir, 0755, true);
$composeFiles = [];
$scan = @scandir($composeDir);
if ($scan) {
    foreach ($scan as $f) {
        if (preg_match('/\.(ya?ml)$/i', $f)) {
            $composeFiles[] = $composeDir . '/' . $f;
        }
    }
}

// Container counts per pod
$podContainers = [];
foreach ($pods as $p) {
    $podName = $p['Name'] ?? $p['name'] ?? '';
    if ($podName !== '') {
        $ctJson = shell_exec("podman pod inspect " . escapeshellarg($podName) . " --format json 2>/dev/null");
        $inspect = json_decode($ctJson ?: '{}', true);
        $podContainers[$podName] = $inspect['Containers'] ?? $inspect['containers'] ?? [];
    }
}

$runningCount = 0;
foreach ($pods as $p) {
    $status = strtolower($p['Status'] ?? $p['status'] ?? '');
    if (str_contains($status, 'running')) $runningCount++;
}
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-cicd.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header"><h1>Compose Stacks</h1><p>Podman pod and compose stack management — <?= count($pods) ?> pods, <?= count($composeFiles) ?> compose files</p></div>

<div class="grid-4" style="margin-bottom:1rem">
<div class="stat-card"><div class="stat-value"><?= count($pods) ?></div><div class="stat-label">Total Pods</div></div>
<div class="stat-card"><div class="stat-value"><?= $runningCount ?></div><div class="stat-label">Running</div></div>
<div class="stat-card"><div class="stat-value"><?= count($composeFiles) ?></div><div class="stat-label">Compose Files</div></div>
<div class="stat-card"><div class="stat-value"><?= h($composeDir) ?></div><div class="stat-label" style="font-size:.68rem">Compose Directory</div></div>
</div>

<div class="tabs">
<button class="tab active" data-t="stacks">Stacks</button>
<button class="tab" data-t="deploy">Deploy</button>
<button class="tab" data-t="editor">Compose Editor</button>
</div>

<!-- Stacks tab -->
<div class="tab-content active" id="t-stacks">
<?php if (isset($deployOut)): ?>
<div class="card" style="margin-bottom:1rem;border-color:var(--dnas-green)">
<div class="card-header">Deploy Output</div>
<pre style="padding:.8rem;font-size:.78rem;background:var(--bg-accent);border-radius:0 0 8px 8px;line-height:1.6;max-height:200px;overflow-y:auto"><?= h($deployOut ?? 'No output') ?></pre>
</div>
<?php endif; ?>

<div class="card">
<div class="card-header">Active Pods <span style="color:var(--text-secondary);font-weight:400;font-size:.82rem">(<?= count($pods) ?>)</span></div>
<?php if (empty($pods)): ?>
<p style="padding:1.5rem;text-align:center;color:var(--text-secondary)">No Podman pods found. Deploy a compose stack or create pods with <code>podman-compose up -d</code>.</p>
<?php else: ?>
<table>
<tr><th>Pod</th><th>Status</th><th>Containers</th><th>Infra Container</th><th>Created</th><th>Actions</th></tr>
<?php foreach ($pods as $p):
    $name = $p['Name'] ?? $p['name'] ?? '';
    $status = $p['Status'] ?? $p['status'] ?? '';
    $statusLower = strtolower($status);
    $badgeClass = str_contains($statusLower, 'running') ? 'badge-green' : (str_contains($statusLower, 'exited') || str_contains($statusLower, 'stopped') ? 'badge-red' : 'badge-amber');
    $ctrs = $p['Containers'] ?? $p['containers'] ?? [];
    $ctrCount = is_array($ctrs) ? count($ctrs) : (int)$ctrs;
    $infraId = $p['InfraId'] ?? $p['infra_id'] ?? '';
    $infraShort = $infraId ? substr($infraId, 0, 12) : '-';
    $created = $p['Created'] ?? $p['created'] ?? '';
    if ($created) {
        $ts = strtotime($created);
        $created = $ts ? date('Y-m-d H:i', $ts) : $created;
    }
?>
<tr>
    <td><strong><?= h($name) ?></strong></td>
    <td><span class="badge <?= $badgeClass ?>"><?= h($status) ?></span></td>
    <td><?= $ctrCount ?></td>
    <td><code style="font-size:.72rem"><?= h($infraShort) ?></code></td>
    <td style="font-size:.78rem"><?= h($created) ?></td>
    <td style="white-space:nowrap">
        <?php if (!str_contains($statusLower, 'running')): ?>
        <form method="post" style="display:inline"><input type="hidden" name="action" value="pod_start"><input type="hidden" name="name" value="<?= h($name) ?>"><button type="submit" class="btn btn-xs btn-ghost">Start</button></form>
        <?php else: ?>
        <form method="post" style="display:inline"><input type="hidden" name="action" value="pod_stop"><input type="hidden" name="name" value="<?= h($name) ?>"><button type="submit" class="btn btn-xs btn-ghost">Stop</button></form>
        <form method="post" style="display:inline"><input type="hidden" name="action" value="pod_restart"><input type="hidden" name="name" value="<?= h($name) ?>"><button type="submit" class="btn btn-xs btn-ghost">Restart</button></form>
        <?php endif; ?>
        <form method="post" style="display:inline" onsubmit="return confirm('Remove pod <?= h($name) ?>? This will stop and delete all containers in this pod.')"><input type="hidden" name="action" value="pod_remove"><input type="hidden" name="name" value="<?= h($name) ?>"><button type="submit" class="btn btn-xs" style="color:var(--red)">Remove</button></form>
    </td>
</tr>
<?php
    // Show containers within this pod
    $ctrList = $podContainers[$name] ?? [];
    if (!empty($ctrList)):
?>
<tr><td colspan="6" style="padding:0 1rem .8rem 2rem;background:var(--bg-tertiary)">
<table style="font-size:.82rem;margin:0;width:100%">
<tr><th style="font-size:.72rem">Container</th><th style="font-size:.72rem">ID</th><th style="font-size:.72rem">State</th></tr>
<?php foreach ($ctrList as $ct):
    $ctName = $ct['Name'] ?? $ct['name'] ?? '';
    $ctId = substr($ct['Id'] ?? $ct['id'] ?? '', 0, 12);
    $ctState = $ct['State'] ?? $ct['state'] ?? '';
    $ctBadge = strtolower($ctState) === 'running' ? 'badge-green' : 'badge-red';
?>
<tr><td><?= h($ctName) ?></td><td><code style="font-size:.72rem"><?= h($ctId) ?></code></td><td><span class="badge <?= $ctBadge ?>"><?= h($ctState) ?></span></td></tr>
<?php endforeach; ?>
</table>
</td></tr>
<?php endif; ?>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>
</div>

<!-- Deploy tab -->
<div class="tab-content" id="t-deploy">
<div class="card">
<div class="card-header">Deploy Compose Stack</div>
<form method="post" enctype="multipart/form-data" style="padding:.8rem">
<input type="hidden" name="action" value="deploy_compose">
<div class="grid-2" style="gap:.8rem">
<div>
    <label style="font-size:.78rem;color:var(--text-secondary)">Stack Name</label>
    <input name="stack_name" placeholder="my-stack" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px">
</div>
<div>
    <label style="font-size:.78rem;color:var(--text-secondary)">Upload Compose File</label>
    <input type="file" name="compose_file" accept=".yml,.yaml" style="width:100%;padding:.4rem;border:1px solid var(--border-light);border-radius:6px;font-size:.82rem">
</div>
</div>
<div style="margin-top:.8rem">
    <label style="font-size:.78rem;color:var(--text-secondary)">Or paste YAML directly</label>
    <textarea name="compose_yaml" rows="12" placeholder="version: '3'
services:
  web:
    image: nginx:alpine
    ports:
      - '8080:80'" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px;font-family:var(--mono);font-size:.8rem;resize:vertical"></textarea>
</div>
<button type="submit" class="btn btn-primary" style="margin-top:.8rem">Deploy Stack</button>
<p style="font-size:.75rem;color:var(--text-secondary);margin-top:.5rem">Files are saved to <code><?= h($composeDir) ?></code> and deployed with <code>podman-compose up -d</code>.</p>
</form>
</div>
</div>

<!-- Compose Editor tab -->
<div class="tab-content" id="t-editor">
<div class="card">
<div class="card-header">Compose File Editor</div>
<?php if (empty($composeFiles)): ?>
<p style="padding:1.5rem;text-align:center;color:var(--text-secondary)">No compose files found in <code><?= h($composeDir) ?></code>. Deploy a stack first or upload a compose file.</p>
<?php else: ?>
<div style="padding:.8rem">
<label style="font-size:.78rem;color:var(--text-secondary)">Select File</label>
<select id="compose-file-select" onchange="loadComposeFile()" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px">
<?php foreach ($composeFiles as $f): ?>
<option value="<?= h($f) ?>"><?= h(basename($f)) ?></option>
<?php endforeach; ?>
</select>

<form method="post" style="margin-top:.8rem" id="editor-form">
<input type="hidden" name="file_path" id="editor-file-path" value="<?= h($composeFiles[0] ?? '') ?>">

<div id="save-form-fields">
<input type="hidden" name="action" value="save_compose">
<textarea name="file_content" id="compose-editor" rows="20" style="width:100%;padding:.8rem;border:1px solid var(--border-light);border-radius:6px;font-family:var(--mono);font-size:.8rem;resize:vertical;line-height:1.5"><?php
if (!empty($composeFiles[0]) && is_file($composeFiles[0])) {
    echo h(file_get_contents($composeFiles[0]));
}
?></textarea>
</div>

<div style="display:flex;gap:.5rem;margin-top:.8rem">
<button type="submit" class="btn btn-primary btn-sm">Save</button>
<button type="button" class="btn btn-ghost btn-sm" onclick="validateYaml()">Validate YAML</button>
<button type="button" class="btn btn-ghost btn-sm" onclick="deployFromEditor()">Deploy</button>
</div>
<div id="editor-status" style="margin-top:.5rem;font-size:.82rem"></div>
</form>
</div>
<?php endif; ?>
</div>
</div>

<script>
document.querySelectorAll('.tab').forEach(t => t.addEventListener('click', () => {
    document.querySelectorAll('.tab').forEach(x => x.classList.remove('active'));
    document.querySelectorAll('.tab-content').forEach(x => x.classList.remove('active'));
    t.classList.add('active');
    document.getElementById('t-' + t.dataset.t).classList.add('active');
}));

const composeContents = {};
<?php foreach ($composeFiles as $f): ?>
composeContents[<?= json_encode($f) ?>] = <?= json_encode(is_file($f) ? file_get_contents($f) : '') ?>;
<?php endforeach; ?>

function loadComposeFile() {
    const sel = document.getElementById('compose-file-select');
    const path = sel.value;
    document.getElementById('editor-file-path').value = path;
    const editor = document.getElementById('compose-editor');
    // Save current edits before switching
    const prevPath = document.getElementById('editor-file-path').value;
    if (composeContents[path] !== undefined) {
        editor.value = composeContents[path];
    }
    document.getElementById('editor-status').innerHTML = '';
}

function validateYaml() {
    const content = document.getElementById('compose-editor').value;
    const status = document.getElementById('editor-status');
    // Basic YAML validation — check for tab characters and obvious syntax issues
    if (content.includes('\t')) {
        status.innerHTML = '<span style="color:var(--red)">Warning: YAML should use spaces, not tabs.</span>';
        return;
    }
    if (content.trim() === '') {
        status.innerHTML = '<span style="color:var(--red)">File is empty.</span>';
        return;
    }
    // Check for basic structure
    if (content.includes('version:') || content.includes('services:')) {
        status.innerHTML = '<span style="color:var(--dnas-green)">YAML structure looks valid (basic check passed).</span>';
    } else {
        status.innerHTML = '<span style="color:var(--amber)">Warning: No "services:" or "version:" key found. May not be a valid compose file.</span>';
    }
    if (typeof ssToast === 'function') ssToast('Validation complete', '');
}

function deployFromEditor() {
    if (!confirm('Deploy this compose file?')) return;
    const form = document.getElementById('editor-form');
    const actionField = form.querySelector('[name="action"]');
    actionField.value = 'deploy_file';
    form.submit();
}
</script>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

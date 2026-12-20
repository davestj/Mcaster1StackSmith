<?php
$page_id = 'volumes'; $page_title = 'Block Storage';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

/* ── POST handler ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    switch ($action) {
        case 'create_volume':
            $name = trim($_POST['name'] ?? '');
            if ($name !== '') {
                $cmd = "podman volume create " . escapeshellarg($name);
                $labels = trim($_POST['labels'] ?? '');
                if ($labels !== '') {
                    // Parse comma-separated key=value labels
                    foreach (explode(',', $labels) as $label) {
                        $label = trim($label);
                        if ($label !== '') $cmd .= " --label " . escapeshellarg($label);
                    }
                }
                shell_exec($cmd . " 2>&1");
            }
            break;
        case 'remove_volume':
            $name = trim($_POST['name'] ?? '');
            if ($name !== '') {
                shell_exec("podman volume rm " . escapeshellarg($name) . " 2>&1");
            }
            break;
    }
    header('Location: /volumes.php');
    return;
}

/* ── Data ── */
$kc = '/etc/kubernetes-mcaster1k8.yaml';

// Podman volumes
$podmanVols = json_decode(shell_exec("podman volume ls --format json 2>/dev/null") ?: '[]', true) ?: [];

// K8s PVCs
$pvcs = json_decode(shell_exec("KUBECONFIG=$kc /usr/bin/kubectl get pvc -A -o json 2>/dev/null") ?: '{"items":[]}', true);
$pvcList = $pvcs['items'] ?? [];

// K8s Storage Classes
$scs = json_decode(shell_exec("KUBECONFIG=$kc /usr/bin/kubectl get storageclasses -o json 2>/dev/null") ?: '{"items":[]}', true);
$scList = $scs['items'] ?? [];

// Calculate total capacity from PVCs
$totalCapacity = '0';
$totalBytes = 0;
foreach ($pvcList as $pvc) {
    $cap = $pvc['status']['capacity']['storage'] ?? '';
    if (preg_match('/^(\d+)(Gi|Mi|Ti)$/', $cap, $m)) {
        $val = (int)$m[1];
        switch ($m[2]) {
            case 'Ti': $totalBytes += $val * 1099511627776; break;
            case 'Gi': $totalBytes += $val * 1073741824; break;
            case 'Mi': $totalBytes += $val * 1048576; break;
        }
    }
}
if ($totalBytes >= 1099511627776) $totalCapacity = round($totalBytes / 1099511627776, 1) . ' Ti';
elseif ($totalBytes >= 1073741824) $totalCapacity = round($totalBytes / 1073741824, 1) . ' Gi';
elseif ($totalBytes >= 1048576) $totalCapacity = round($totalBytes / 1048576, 1) . ' Mi';
else $totalCapacity = $totalBytes . ' B';
if ($totalBytes === 0) $totalCapacity = '0';
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-storage.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header"><h1>Block Storage</h1><p>Podman volumes + Longhorn persistent volumes + storage classes</p></div>

<div class="grid-4" style="margin-bottom:1rem">
<div class="stat-card"><div class="stat-value"><?= count($podmanVols) ?></div><div class="stat-label">Podman Volumes</div></div>
<div class="stat-card"><div class="stat-value"><?= count($pvcList) ?></div><div class="stat-label">K8s PVCs</div></div>
<div class="stat-card"><div class="stat-value"><?= count($scList) ?></div><div class="stat-label">Storage Classes</div></div>
<div class="stat-card"><div class="stat-value"><?= h($totalCapacity) ?></div><div class="stat-label">Total PVC Capacity</div></div>
</div>

<div class="tabs">
<button class="tab active" data-t="podman">Podman Volumes</button>
<button class="tab" data-t="pvcs">K8s Persistent Volumes</button>
<button class="tab" data-t="sc">Storage Classes</button>
</div>

<!-- Podman Volumes -->
<div class="tab-content active" id="t-podman">

<div class="card" style="margin-bottom:1rem">
<div class="card-header">Create Volume</div>
<form method="post" style="padding:.8rem">
<input type="hidden" name="action" value="create_volume">
<div class="grid-3" style="gap:.8rem;align-items:flex-end">
<div><label style="font-size:.78rem;color:var(--text-secondary)">Name</label><input name="name" required placeholder="my-volume" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Driver</label><input name="driver" value="local" disabled style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px;background:var(--bg-tertiary)"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Labels (optional, comma-separated)</label><input name="labels" placeholder="app=myapp,env=prod" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
</div>
<button type="submit" class="btn btn-primary btn-sm" style="margin-top:.8rem">Create Volume</button>
</form>
</div>

<div class="card">
<div class="card-header">Podman Volumes <span style="color:var(--text-secondary);font-weight:400;font-size:.82rem">(<?= count($podmanVols) ?>)</span></div>
<?php if (empty($podmanVols)): ?>
<p style="padding:1.5rem;text-align:center;color:var(--text-secondary)">No Podman volumes found. Create one above or volumes will appear when containers use named volumes.</p>
<?php else: ?>
<table>
<tr><th>Name</th><th>Driver</th><th>Mountpoint</th><th>Created</th><th>Actions</th></tr>
<?php foreach ($podmanVols as $v):
    $name = $v['Name'] ?? $v['name'] ?? '';
    $driver = $v['Driver'] ?? $v['driver'] ?? 'local';
    $mount = $v['Mountpoint'] ?? $v['mountpoint'] ?? $v['MountPoint'] ?? '';
    $created = $v['CreatedAt'] ?? $v['Created'] ?? $v['created'] ?? '';
    if ($created) {
        $ts = strtotime($created);
        $created = $ts ? date('Y-m-d H:i', $ts) : $created;
    }
?>
<tr>
    <td><strong><?= h($name) ?></strong></td>
    <td><?= h($driver) ?></td>
    <td><code style="font-size:.72rem"><?= h($mount ?: '-') ?></code></td>
    <td style="font-size:.78rem"><?= h($created) ?></td>
    <td style="white-space:nowrap">
        <button type="button" class="btn btn-xs btn-ghost" onclick="inspectVolume(<?= h(json_encode($name)) ?>)">Inspect</button>
        <form method="post" style="display:inline" onsubmit="return confirm('Remove volume <?= h($name) ?>? Data will be lost.')">
            <input type="hidden" name="action" value="remove_volume">
            <input type="hidden" name="name" value="<?= h($name) ?>">
            <button type="submit" class="btn btn-xs" style="color:var(--red)">Remove</button>
        </form>
    </td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>
</div>

<!-- K8s PVCs -->
<div class="tab-content" id="t-pvcs">
<div class="card">
<div class="card-header">Persistent Volume Claims <span style="color:var(--text-secondary);font-weight:400;font-size:.82rem">(<?= count($pvcList) ?>) — read-only</span></div>
<?php if (empty($pvcList)): ?>
<p style="padding:1.5rem;text-align:center;color:var(--text-secondary)">No Kubernetes PVCs found. PVCs are created via YAML manifests or Helm charts.</p>
<?php else: ?>
<table>
<tr><th>Name</th><th>Namespace</th><th>Status</th><th>Capacity</th><th>Access Mode</th><th>Storage Class</th></tr>
<?php foreach ($pvcList as $pvc):
    $meta = $pvc['metadata'] ?? [];
    $spec = $pvc['spec'] ?? [];
    $status = $pvc['status'] ?? [];
    $phase = $status['phase'] ?? '';
    $phaseBadge = strtolower($phase) === 'bound' ? 'badge-green' : (strtolower($phase) === 'pending' ? 'badge-amber' : 'badge-red');
    $accessModes = implode(', ', $spec['accessModes'] ?? []);
?>
<tr>
    <td><strong><?= h($meta['name'] ?? '') ?></strong></td>
    <td><code><?= h($meta['namespace'] ?? '') ?></code></td>
    <td><span class="badge <?= $phaseBadge ?>"><?= h($phase) ?></span></td>
    <td><?= h($status['capacity']['storage'] ?? '-') ?></td>
    <td style="font-size:.78rem"><?= h($accessModes) ?></td>
    <td><?= h($spec['storageClassName'] ?? '') ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>
</div>

<!-- Storage Classes -->
<div class="tab-content" id="t-sc">
<div class="card">
<div class="card-header">Storage Classes <span style="color:var(--text-secondary);font-weight:400;font-size:.82rem">(<?= count($scList) ?>) — read-only</span></div>
<?php if (empty($scList)): ?>
<p style="padding:1.5rem;text-align:center;color:var(--text-secondary)">No Kubernetes storage classes found.</p>
<?php else: ?>
<table>
<tr><th>Name</th><th>Provisioner</th><th>Reclaim Policy</th><th>Volume Binding</th><th>Default</th></tr>
<?php foreach ($scList as $sc):
    $meta = $sc['metadata'] ?? [];
    $isDefault = ($meta['annotations']['storageclass.kubernetes.io/is-default-class'] ?? '') === 'true';
?>
<tr>
    <td><strong><?= h($meta['name'] ?? '') ?></strong></td>
    <td><?= h($sc['provisioner'] ?? '') ?></td>
    <td><?= h($sc['reclaimPolicy'] ?? '') ?></td>
    <td style="font-size:.78rem"><?= h($sc['volumeBindingMode'] ?? '') ?></td>
    <td><?= $isDefault ? '<span class="badge badge-green">Default</span>' : '' ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>

<?php
// Longhorn info card if present
$hasLonghorn = false;
foreach ($scList as $sc) {
    if (str_contains($sc['provisioner'] ?? '', 'longhorn')) { $hasLonghorn = true; break; }
}
if ($hasLonghorn):
?>
<div class="card" style="margin-top:1rem;border-color:var(--dnas-green)">
<div class="card-header">Longhorn Storage</div>
<div style="padding:.8rem">
<p style="font-size:.82rem;color:var(--text-secondary);margin-bottom:.5rem">Longhorn is the default distributed block storage provisioner for this cluster.</p>
<table style="font-size:.82rem">
<tr><td style="color:var(--text-secondary);width:120px">Provisioner</td><td><code>driver.longhorn.io</code></td></tr>
<tr><td style="color:var(--text-secondary)">Replicas</td><td>Default: 3 (configurable per PVC)</td></tr>
<tr><td style="color:var(--text-secondary)">Dashboard</td><td><a href="http://longhorn.mcaster1.local" target="_blank" style="color:var(--primary)">longhorn.mcaster1.local</a></td></tr>
</table>
</div>
</div>
<?php endif; ?>
</div>

<!-- Inspect Modal -->
<div id="vol-inspect-modal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.5);z-index:1000;justify-content:center;align-items:center">
<div style="background:var(--bg-white);border-radius:8px;max-width:700px;width:90%;max-height:80vh;overflow:auto;box-shadow:0 12px 40px rgba(0,0,0,.2)">
<div style="display:flex;justify-content:space-between;align-items:center;padding:.8rem 1rem;border-bottom:1px solid var(--border-light)">
<h3 style="margin:0;font-size:.95rem" id="inspect-title">Volume Details</h3>
<button onclick="closeInspect()" style="background:none;border:none;font-size:1.2rem;cursor:pointer;color:var(--text-secondary)">&times;</button>
</div>
<pre id="inspect-content" style="padding:1rem;font-size:.78rem;line-height:1.6;margin:0;overflow-x:auto;background:var(--bg-accent)">Loading...</pre>
</div>
</div>

<script>
document.querySelectorAll('.tab').forEach(t => t.addEventListener('click', () => {
    document.querySelectorAll('.tab').forEach(x => x.classList.remove('active'));
    document.querySelectorAll('.tab-content').forEach(x => x.classList.remove('active'));
    t.classList.add('active');
    document.getElementById('t-' + t.dataset.t).classList.add('active');
}));

// Volume inspect via API call
function inspectVolume(name) {
    const modal = document.getElementById('vol-inspect-modal');
    const content = document.getElementById('inspect-content');
    const title = document.getElementById('inspect-title');
    title.textContent = 'Volume: ' + name;
    content.textContent = 'Loading...';
    modal.style.display = 'flex';

    fetch('/api/containers/v1/?action=inspect-volume&name=' + encodeURIComponent(name), {credentials: 'same-origin'})
        .then(r => r.ok ? r.json() : null)
        .then(d => {
            if (d) {
                content.textContent = JSON.stringify(d, null, 2);
            } else {
                // Fallback: show basic info
                content.textContent = 'Inspect API not available.\nVolume: ' + name + '\nUse: podman volume inspect ' + name;
            }
        })
        .catch(() => {
            content.textContent = 'Failed to load volume details.\nUse: podman volume inspect ' + name;
        });
}

function closeInspect() {
    document.getElementById('vol-inspect-modal').style.display = 'none';
}

document.getElementById('vol-inspect-modal').addEventListener('click', function(e) {
    if (e.target === this) closeInspect();
});
</script>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

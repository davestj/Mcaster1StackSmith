<?php
$page_id = 'cloud-containers'; $page_title = 'Cloud Containers';

/* ── POST handler MUST run before ANY HTML output ── */
$action_msg = '';
$action_err = '';
$cur_server = $_POST['server'] ?? ($_GET['server'] ?? 'us-west');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/app/inc/config.php';
    require_once __DIR__ . '/app/inc/traits.db.class.php';
    require_once __DIR__ . '/app/inc/auth.php';
    $user = ss_current_user();
    if (!$user) { http_response_code(401); echo json_encode(['error' => 'unauthorized']); exit; }
    require_once __DIR__ . '/app/inc/cloud-agent.php';
    if (!isset(CLOUD_AGENT_SERVERS[$cur_server])) $cur_server = 'us-west';

    $action = $_POST['action'] ?? '';

    if ($action === 'container_action') {
        $cid  = trim($_POST['container_id'] ?? '');
        $verb = $_POST['verb'] ?? '';
        if ($cid && in_array($verb, ['start','stop','restart','remove'])) {
            $result = cloudAgent($cur_server, "/containers/$cid/$verb", 'POST');
            if ($result && !isset($result['error'])) {
                $action_msg = "Container $verb: $cid";
            } else {
                $action_err = $result['error'] ?? "Failed to $verb container";
            }
        }
    } elseif ($action === 'run_container') {
        $image   = trim($_POST['image'] ?? '');
        $name    = trim($_POST['cname'] ?? '');
        $restart = $_POST['restart_policy'] ?? 'no';
        $detach  = isset($_POST['detach']);
        $ports   = [];
        $envs    = [];
        $vols    = [];
        if (!empty($_POST['port_host']) && is_array($_POST['port_host'])) {
            foreach ($_POST['port_host'] as $i => $ph) {
                $pc = $_POST['port_container'][$i] ?? '';
                if ($ph && $pc) $ports[] = "$ph:$pc";
            }
        }
        if (!empty($_POST['env_key']) && is_array($_POST['env_key'])) {
            foreach ($_POST['env_key'] as $i => $ek) {
                $ev = $_POST['env_val'][$i] ?? '';
                if ($ek) $envs[] = "$ek=$ev";
            }
        }
        if (!empty($_POST['vol_host']) && is_array($_POST['vol_host'])) {
            foreach ($_POST['vol_host'] as $i => $vh) {
                $vc = $_POST['vol_container'][$i] ?? '';
                if ($vh && $vc) $vols[] = "$vh:$vc";
            }
        }
        if ($image) {
            $body = ['image' => $image, 'detach' => $detach, 'restart_policy' => $restart];
            if ($name)         $body['name']    = $name;
            if (count($ports)) $body['ports']   = $ports;
            if (count($envs))  $body['env']     = $envs;
            if (count($vols))  $body['volumes'] = $vols;
            $result = cloudAgent($cur_server, '/containers/run', 'POST', $body);
            if ($result && !isset($result['error'])) {
                $action_msg = "Container created from image: $image";
            } else {
                $action_err = $result['error'] ?? 'Failed to create container';
            }
        } else {
            $action_err = 'Image name is required';
        }
    } elseif ($action === 'pull_image') {
        $image = trim($_POST['image'] ?? '');
        if ($image) {
            $result = cloudAgent($cur_server, '/images/pull', 'POST', ['image' => $image]);
            if ($result && !isset($result['error'])) {
                $action_msg = "Image pulled: $image";
            } else {
                $action_err = $result['error'] ?? 'Failed to pull image';
            }
        }
    } elseif ($action === 'remove_image') {
        $image_id = trim($_POST['image_id'] ?? '');
        if ($image_id) {
            $result = cloudAgent($cur_server, '/images/' . urlencode($image_id), 'DELETE');
            if ($result && !isset($result['error'])) {
                $action_msg = "Image removed: $image_id";
            } else {
                $action_err = $result['error'] ?? 'Failed to remove image';
            }
        }
    } elseif ($action === 'create_network') {
        $net_name   = trim($_POST['net_name'] ?? '');
        $net_driver = trim($_POST['net_driver'] ?? 'bridge');
        $net_subnet = trim($_POST['net_subnet'] ?? '');
        if ($net_name) {
            $body = ['name' => $net_name, 'driver' => $net_driver];
            if ($net_subnet) $body['subnet'] = $net_subnet;
            $result = cloudAgent($cur_server, '/networks', 'POST', $body);
            if ($result && !isset($result['error'])) {
                $action_msg = "Network created: $net_name";
            } else {
                $action_err = $result['error'] ?? 'Failed to create network';
            }
        }
    } elseif ($action === 'remove_network') {
        $net_id = trim($_POST['net_id'] ?? '');
        if ($net_id) {
            $result = cloudAgent($cur_server, '/networks/' . urlencode($net_id), 'DELETE');
            if ($result && !isset($result['error'])) {
                $action_msg = "Network removed";
            } else {
                $action_err = $result['error'] ?? 'Failed to remove network';
            }
        }
    } elseif ($action === 'create_volume') {
        $vol_name = trim($_POST['vol_name'] ?? '');
        if ($vol_name) {
            $result = cloudAgent($cur_server, '/volumes', 'POST', ['name' => $vol_name]);
            if ($result && !isset($result['error'])) {
                $action_msg = "Volume created: $vol_name";
            } else {
                $action_err = $result['error'] ?? 'Failed to create volume';
            }
        }
    } elseif ($action === 'remove_volume') {
        $vol_name = trim($_POST['vol_name'] ?? '');
        if ($vol_name) {
            $result = cloudAgent($cur_server, '/volumes/' . urlencode($vol_name), 'DELETE');
            if ($result && !isset($result['error'])) {
                $action_msg = "Volume removed: $vol_name";
            } else {
                $action_err = $result['error'] ?? 'Failed to remove volume';
            }
        }
    } elseif ($action === 'search_registry') {
        /* handled in JS */
    }
}

/* ── Normal page render ── */
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/cloud-agent.php';
if (!isset(CLOUD_AGENT_SERVERS[$cur_server])) $cur_server = 'us-west';

/* ── Fetch container data from selected server ── */
$containers_data = cloudAgent($cur_server, '/containers');
$images_data     = cloudAgent($cur_server, '/images');
$networks_data   = cloudAgent($cur_server, '/networks');
$volumes_data    = cloudAgent($cur_server, '/volumes');

$containers = [];
if ($containers_data) {
    $containers = $containers_data['containers'] ?? (is_array($containers_data) && !isset($containers_data['error']) ? $containers_data : []);
}
$images = [];
if ($images_data) {
    $images = $images_data['images'] ?? (is_array($images_data) && !isset($images_data['error']) ? $images_data : []);
}
$networks = [];
if ($networks_data) {
    $networks = $networks_data['networks'] ?? (is_array($networks_data) && !isset($networks_data['error']) ? $networks_data : []);
}
$volumes = [];
if ($volumes_data) {
    $volumes = $volumes_data['volumes'] ?? $volumes_data['Volumes'] ?? (is_array($volumes_data) && !isset($volumes_data['error']) ? $volumes_data : []);
}

$running_count = count(array_filter($containers, fn($c) => ($c['state'] ?? $c['status'] ?? '') === 'running'));
$server_ip = CLOUD_AGENT_SERVERS[$cur_server] ?? $cur_server;

function cc_fmt_size(int $bytes): string {
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
    if ($bytes < 1073741824) return round($bytes / 1048576, 1) . ' MB';
    return round($bytes / 1073741824, 2) . ' GB';
}
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<!-- Page header -->
<div class="page-header">
    <h1>Cloud Containers</h1>
    <p>Container management on <?= h(strtoupper($cur_server)) ?> (<?= h($server_ip) ?>)</p>
</div>

<!-- Server selector -->
<div style="margin-bottom:1rem;display:flex;align-items:center;gap:.5rem">
    <label style="font-size:.82rem;font-weight:600;color:var(--text-secondary)">Server:</label>
    <?php foreach (CLOUD_AGENT_SERVERS as $key => $ip): ?>
        <a href="?server=<?= h($key) ?>" class="ec2-btn ec2-btn-sm <?= $key === $cur_server ? 'ec2-btn-primary' : '' ?>">
            <?= h(strtoupper($key)) ?> (<?= h($ip) ?>)
        </a>
    <?php endforeach; ?>
</div>

<!-- Action messages -->
<?php if ($action_msg): ?>
<div style="padding:.6rem 1rem;background:rgba(34,197,94,.12);border:1px solid rgba(34,197,94,.3);border-radius:var(--radius);margin-bottom:1rem;color:#22c55e;font-size:.85rem;font-weight:600">
    <?= h($action_msg) ?>
</div>
<?php endif; ?>
<?php if ($action_err): ?>
<div style="padding:.6rem 1rem;background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.3);border-radius:var(--radius);margin-bottom:1rem;color:#ef4444;font-size:.85rem;font-weight:600">
    <?= h($action_err) ?>
</div>
<?php endif; ?>

<!-- Stat cards -->
<div class="grid-4" style="margin-bottom:1.25rem">
    <div class="stat-card">
        <div class="stat-value"><?= count($containers) ?></div>
        <div class="stat-label">Total Containers</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="-webkit-text-fill-color:var(--dnas-green)"><?= $running_count ?></div>
        <div class="stat-label">Running</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= count($images) ?></div>
        <div class="stat-label">Images</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= count($volumes) ?></div>
        <div class="stat-label">Volumes</div>
    </div>
</div>

<!-- Tabs -->
<div class="tabs">
    <button class="tab active" data-t="containers">Containers</button>
    <button class="tab" data-t="images">Images</button>
    <button class="tab" data-t="run">Run Container</button>
    <button class="tab" data-t="networks">Networks</button>
    <button class="tab" data-t="volumes">Volumes</button>
    <button class="tab" data-t="registry">Registry</button>
</div>

<!-- ═══ TAB: Containers ═══ -->
<div class="tab-content active" id="t-containers">
    <div class="card">
        <div class="card-header">
            <span>Containers <span style="font-weight:400;color:var(--text-light);font-size:.8rem">(<?= count($containers) ?>)</span></span>
            <button class="ec2-btn ec2-btn-sm" onclick="location.reload()">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6"/><path d="M1 20v-6h6"/><path d="M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/></svg>
                Refresh
            </button>
        </div>
        <?php if (count($containers) > 0): ?>
        <div class="ec2-grid-container">
            <table class="ec2-grid">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Image</th>
                        <th>State</th>
                        <th>Status</th>
                        <th>Ports</th>
                        <th>Created</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($containers as $c):
                    $cname   = $c['name'] ?? $c['Names'] ?? '—';
                    $cimage  = $c['image'] ?? $c['Image'] ?? '—';
                    $cstate  = $c['state'] ?? $c['State'] ?? 'unknown';
                    $cstatus = $c['status'] ?? $c['Status'] ?? '—';
                    $cports  = $c['ports'] ?? $c['Ports'] ?? [];
                    if (is_string($cports)) $cports = [$cports];
                    $ccreated = $c['created'] ?? $c['Created'] ?? '';
                    if (is_numeric($ccreated)) $ccreated = date('Y-m-d H:i', (int)$ccreated);
                    $cid     = $c['id'] ?? $c['Id'] ?? '';
                    $state_badge = 'badge-gray';
                    if ($cstate === 'running') $state_badge = 'badge-green';
                    elseif ($cstate === 'exited' || $cstate === 'dead') $state_badge = 'badge-red';
                    elseif ($cstate === 'paused' || $cstate === 'created') $state_badge = 'badge-amber';
                ?>
                    <tr>
                        <td style="font-weight:600"><?= h($cname) ?></td>
                        <td style="font-size:.78rem"><?= h($cimage) ?></td>
                        <td><span class="badge <?= $state_badge ?>"><?= h($cstate) ?></span></td>
                        <td style="font-size:.78rem;color:var(--text-secondary)"><?= h($cstatus) ?></td>
                        <td><code style="font-size:.72rem"><?= h(implode(', ', $cports) ?: '—') ?></code></td>
                        <td style="font-size:.78rem"><?= h($ccreated) ?></td>
                        <td style="white-space:nowrap">
                            <?php if ($cstate === 'running'): ?>
                            <form method="post" style="display:inline">
                                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                                <input type="hidden" name="action" value="container_action">
                                <input type="hidden" name="container_id" value="<?= h($cid) ?>">
                                <input type="hidden" name="verb" value="stop">
                                <button type="submit" class="ec2-btn ec2-btn-sm" style="font-size:.72rem">Stop</button>
                            </form>
                            <form method="post" style="display:inline">
                                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                                <input type="hidden" name="action" value="container_action">
                                <input type="hidden" name="container_id" value="<?= h($cid) ?>">
                                <input type="hidden" name="verb" value="restart">
                                <button type="submit" class="ec2-btn ec2-btn-sm" style="font-size:.72rem">Restart</button>
                            </form>
                            <?php else: ?>
                            <form method="post" style="display:inline">
                                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                                <input type="hidden" name="action" value="container_action">
                                <input type="hidden" name="container_id" value="<?= h($cid) ?>">
                                <input type="hidden" name="verb" value="start">
                                <button type="submit" class="ec2-btn ec2-btn-sm ec2-btn-primary" style="font-size:.72rem">Start</button>
                            </form>
                            <?php endif; ?>
                            <button class="ec2-btn ec2-btn-sm" style="font-size:.72rem" onclick="showLogs('<?= h($cid) ?>', '<?= h($cname) ?>')">Logs</button>
                            <form method="post" style="display:inline" onsubmit="return confirm('Remove container <?= h($cname) ?>?')">
                                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                                <input type="hidden" name="action" value="container_action">
                                <input type="hidden" name="container_id" value="<?= h($cid) ?>">
                                <input type="hidden" name="verb" value="remove">
                                <button type="submit" class="ec2-btn ec2-btn-sm ec2-btn-danger" style="font-size:.72rem">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="ec2-empty"><p>No containers found. Agent may be unreachable.</p></div>
        <?php endif; ?>
    </div>
</div>

<!-- ═══ TAB: Images ═══ -->
<div class="tab-content" id="t-images">
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">
            <span>Pull Image</span>
        </div>
        <div style="padding:.75rem">
            <form method="post" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="pull_image">
                <div style="flex:1;min-width:250px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Image Name</label>
                    <input type="text" name="image" class="ec2-input" placeholder="nginx:alpine" required>
                </div>
                <button type="submit" class="ec2-btn ec2-btn-primary">Pull</button>
            </form>
        </div>
    </div>
    <div class="card">
        <div class="card-header">
            <span>Images <span style="font-weight:400;color:var(--text-light);font-size:.8rem">(<?= count($images) ?>)</span></span>
        </div>
        <?php if (count($images) > 0): ?>
        <div class="ec2-grid-container">
            <table class="ec2-grid">
                <thead>
                    <tr>
                        <th>Repository</th>
                        <th>Tag</th>
                        <th>Size</th>
                        <th>Created</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($images as $img):
                    $repo    = $img['repository'] ?? $img['repo'] ?? $img['RepoTags'][0] ?? '—';
                    $tag     = $img['tag'] ?? '';
                    if (!$tag && strpos($repo, ':') !== false) {
                        [$repo, $tag] = explode(':', $repo, 2);
                    }
                    if (!$tag) $tag = 'latest';
                    $size    = isset($img['size']) ? cc_fmt_size((int)$img['size']) : ($img['Size'] ?? '—');
                    $created = $img['created'] ?? $img['Created'] ?? '';
                    if (is_numeric($created)) $created = date('Y-m-d H:i', (int)$created);
                    $img_id  = $img['id'] ?? $img['Id'] ?? '';
                ?>
                    <tr>
                        <td style="font-weight:600;font-size:.82rem"><?= h($repo) ?></td>
                        <td><span class="badge badge-blue"><?= h($tag) ?></span></td>
                        <td style="font-size:.78rem"><?= h(is_string($size) ? $size : cc_fmt_size((int)$size)) ?></td>
                        <td style="font-size:.78rem"><?= h($created) ?></td>
                        <td>
                            <form method="post" style="display:inline" onsubmit="return confirm('Remove this image?')">
                                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                                <input type="hidden" name="action" value="remove_image">
                                <input type="hidden" name="image_id" value="<?= h($img_id) ?>">
                                <button type="submit" class="ec2-btn ec2-btn-sm ec2-btn-danger" style="font-size:.72rem">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="ec2-empty"><p>No images found.</p></div>
        <?php endif; ?>
    </div>
</div>

<!-- ═══ TAB: Run Container ═══ -->
<div class="tab-content" id="t-run">
    <div class="card">
        <div class="card-header">Run New Container</div>
        <div style="padding:1rem">
            <form method="post" id="run-form">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="run_container">

                <div class="ec2-form-row-3">
                    <div>
                        <label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:.3rem">Image *</label>
                        <input type="text" name="image" class="ec2-input" placeholder="nginx:alpine" required>
                    </div>
                    <div>
                        <label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:.3rem">Container Name</label>
                        <input type="text" name="cname" class="ec2-input" placeholder="my-container">
                    </div>
                    <div>
                        <label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:.3rem">Restart Policy</label>
                        <select name="restart_policy" class="ec2-input">
                            <option value="no">No</option>
                            <option value="always">Always</option>
                            <option value="on-failure">On Failure</option>
                            <option value="unless-stopped">Unless Stopped</option>
                        </select>
                    </div>
                </div>

                <!-- Port mappings -->
                <div style="margin-bottom:.75rem">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.4rem">
                        <label style="font-size:.82rem;font-weight:600">Port Mappings</label>
                        <button type="button" class="ec2-btn ec2-btn-sm" onclick="addRow('ports')">+ Add Port</button>
                    </div>
                    <div id="ports-rows">
                        <div class="port-row" style="display:flex;gap:.5rem;margin-bottom:.3rem">
                            <input type="text" name="port_host[]" class="ec2-input" placeholder="Host port (e.g. 8080)" style="flex:1">
                            <input type="text" name="port_container[]" class="ec2-input" placeholder="Container port (e.g. 80)" style="flex:1">
                            <button type="button" class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="this.parentElement.remove()" style="font-size:.72rem">X</button>
                        </div>
                    </div>
                </div>

                <!-- Environment variables -->
                <div style="margin-bottom:.75rem">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.4rem">
                        <label style="font-size:.82rem;font-weight:600">Environment Variables</label>
                        <button type="button" class="ec2-btn ec2-btn-sm" onclick="addRow('envs')">+ Add Env</button>
                    </div>
                    <div id="envs-rows">
                        <div class="env-row" style="display:flex;gap:.5rem;margin-bottom:.3rem">
                            <input type="text" name="env_key[]" class="ec2-input" placeholder="KEY" style="flex:1">
                            <input type="text" name="env_val[]" class="ec2-input" placeholder="value" style="flex:1">
                            <button type="button" class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="this.parentElement.remove()" style="font-size:.72rem">X</button>
                        </div>
                    </div>
                </div>

                <!-- Volume mounts -->
                <div style="margin-bottom:.75rem">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.4rem">
                        <label style="font-size:.82rem;font-weight:600">Volume Mounts</label>
                        <button type="button" class="ec2-btn ec2-btn-sm" onclick="addRow('vols')">+ Add Volume</button>
                    </div>
                    <div id="vols-rows">
                        <div class="vol-row" style="display:flex;gap:.5rem;margin-bottom:.3rem">
                            <input type="text" name="vol_host[]" class="ec2-input" placeholder="Host path or volume" style="flex:1">
                            <input type="text" name="vol_container[]" class="ec2-input" placeholder="Container path" style="flex:1">
                            <button type="button" class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="this.parentElement.remove()" style="font-size:.72rem">X</button>
                        </div>
                    </div>
                </div>

                <div style="margin-bottom:.75rem">
                    <label style="font-size:.82rem;font-weight:600">
                        <input type="checkbox" name="detach" checked style="margin-right:.4rem"> Run detached
                    </label>
                </div>

                <div class="ec2-form-actions">
                    <button type="submit" class="ec2-btn ec2-btn-primary">Create &amp; Run Container</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ═══ TAB: Networks ═══ -->
<div class="tab-content" id="t-networks">
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">
            <span>Create Network</span>
        </div>
        <div style="padding:.75rem">
            <form method="post" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="create_network">
                <div style="flex:1;min-width:150px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Name</label>
                    <input type="text" name="net_name" class="ec2-input" placeholder="my-network" required>
                </div>
                <div style="min-width:120px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Driver</label>
                    <select name="net_driver" class="ec2-input">
                        <option value="bridge">bridge</option>
                        <option value="host">host</option>
                        <option value="overlay">overlay</option>
                        <option value="macvlan">macvlan</option>
                        <option value="none">none</option>
                    </select>
                </div>
                <div style="flex:1;min-width:150px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Subnet (optional)</label>
                    <input type="text" name="net_subnet" class="ec2-input" placeholder="172.20.0.0/16">
                </div>
                <button type="submit" class="ec2-btn ec2-btn-primary">Create</button>
            </form>
        </div>
    </div>
    <div class="card">
        <div class="card-header">
            <span>Networks <span style="font-weight:400;color:var(--text-light);font-size:.8rem">(<?= count($networks) ?>)</span></span>
        </div>
        <?php if (count($networks) > 0): ?>
        <div class="ec2-grid-container">
            <table class="ec2-grid">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Driver</th>
                        <th>Subnet</th>
                        <th>Gateway</th>
                        <th>Scope</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($networks as $n):
                    $nname   = $n['name'] ?? $n['Name'] ?? '—';
                    $ndriver = $n['driver'] ?? $n['Driver'] ?? '—';
                    $nscope  = $n['scope'] ?? $n['Scope'] ?? '—';
                    $nid     = $n['id'] ?? $n['Id'] ?? $nname;
                    $subnets = $n['subnets'] ?? $n['Subnets'] ?? $n['IPAM']['Config'] ?? [];
                    $subnet  = '';
                    $gateway = '';
                    if (is_array($subnets) && count($subnets) > 0) {
                        $first = $subnets[0] ?? [];
                        $subnet  = $first['Subnet'] ?? $first['subnet'] ?? '';
                        $gateway = $first['Gateway'] ?? $first['gateway'] ?? '';
                    }
                ?>
                    <tr>
                        <td style="font-weight:600"><?= h($nname) ?></td>
                        <td><span class="badge badge-blue"><?= h($ndriver) ?></span></td>
                        <td><code style="font-size:.75rem"><?= h($subnet ?: '—') ?></code></td>
                        <td><code style="font-size:.75rem"><?= h($gateway ?: '—') ?></code></td>
                        <td style="font-size:.78rem"><?= h($nscope) ?></td>
                        <td>
                            <form method="post" style="display:inline" onsubmit="return confirm('Remove network <?= h($nname) ?>?')">
                                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                                <input type="hidden" name="action" value="remove_network">
                                <input type="hidden" name="net_id" value="<?= h($nid) ?>">
                                <button type="submit" class="ec2-btn ec2-btn-sm ec2-btn-danger" style="font-size:.72rem">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="ec2-empty"><p>No networks found.</p></div>
        <?php endif; ?>
    </div>
</div>

<!-- ═══ TAB: Volumes ═══ -->
<div class="tab-content" id="t-volumes">
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">
            <span>Create Volume</span>
        </div>
        <div style="padding:.75rem">
            <form method="post" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="create_volume">
                <div style="flex:1;min-width:250px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Volume Name</label>
                    <input type="text" name="vol_name" class="ec2-input" placeholder="my-volume" required>
                </div>
                <button type="submit" class="ec2-btn ec2-btn-primary">Create</button>
            </form>
        </div>
    </div>
    <div class="card">
        <div class="card-header">
            <span>Volumes <span style="font-weight:400;color:var(--text-light);font-size:.8rem">(<?= count($volumes) ?>)</span></span>
        </div>
        <?php if (count($volumes) > 0): ?>
        <div class="ec2-grid-container">
            <table class="ec2-grid">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Driver</th>
                        <th>Mountpoint</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($volumes as $v):
                    $vname  = $v['Name'] ?? $v['name'] ?? '—';
                    $vdrv   = $v['Driver'] ?? $v['driver'] ?? 'local';
                    $vmount = $v['Mountpoint'] ?? $v['mountpoint'] ?? '';
                ?>
                    <tr>
                        <td style="font-weight:600"><?= h($vname) ?></td>
                        <td><?= h($vdrv) ?></td>
                        <td><code style="font-size:.72rem;color:var(--text-secondary)"><?= h($vmount ?: '—') ?></code></td>
                        <td>
                            <form method="post" style="display:inline" onsubmit="return confirm('Remove volume <?= h($vname) ?>?')">
                                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                                <input type="hidden" name="action" value="remove_volume">
                                <input type="hidden" name="vol_name" value="<?= h($vname) ?>">
                                <button type="submit" class="ec2-btn ec2-btn-sm ec2-btn-danger" style="font-size:.72rem">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="ec2-empty"><p>No volumes found.</p></div>
        <?php endif; ?>
    </div>
</div>

<!-- ═══ TAB: Registry ═══ -->
<div class="tab-content" id="t-registry">
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">
            <span>Search Docker Hub / Registry</span>
        </div>
        <div style="padding:.75rem">
            <div style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                <div style="flex:1;min-width:250px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Search Term</label>
                    <input type="text" id="registry-search-input" class="ec2-input" placeholder="nginx, redis, postgres...">
                </div>
                <button class="ec2-btn ec2-btn-primary" onclick="searchRegistry()">Search</button>
            </div>
        </div>
    </div>
    <div class="card">
        <div class="card-header">Search Results</div>
        <div id="registry-results">
            <div class="ec2-empty"><p>Enter a search term above to find images.</p></div>
        </div>
    </div>
</div>

<!-- Logs Modal -->
<div id="logs-modal" class="ss-modal" style="display:none" onclick="if(event.target===this)this.style.display='none'">
    <div class="ss-modal-content" style="max-width:900px">
        <div class="ss-modal-header">
            <h2 id="logs-modal-title">Container Logs</h2>
            <button class="ss-modal-close" onclick="document.getElementById('logs-modal').style.display='none'">&times;</button>
        </div>
        <pre id="logs-modal-body" style="max-height:500px;overflow:auto;background:var(--bg-tertiary);padding:1rem;border-radius:6px;font-size:.78rem;line-height:1.6;white-space:pre-wrap;word-break:break-all">Loading...</pre>
    </div>
</div>

</main>

<script>
/* ── Tab switching ── */
document.querySelectorAll('.tab').forEach(function(t) {
    t.addEventListener('click', function() {
        document.querySelectorAll('.tab').forEach(function(x) { x.classList.remove('active'); });
        document.querySelectorAll('.tab-content').forEach(function(x) { x.classList.remove('active'); });
        t.classList.add('active');
        document.getElementById('t-' + t.dataset.t).classList.add('active');
    });
});

/* ── Dynamic row add ── */
function addRow(type) {
    var container = document.getElementById(type + '-rows');
    var row;
    if (type === 'ports') {
        row = '<div style="display:flex;gap:.5rem;margin-bottom:.3rem"><input type="text" name="port_host[]" class="ec2-input" placeholder="Host port" style="flex:1"><input type="text" name="port_container[]" class="ec2-input" placeholder="Container port" style="flex:1"><button type="button" class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="this.parentElement.remove()" style="font-size:.72rem">X</button></div>';
    } else if (type === 'envs') {
        row = '<div style="display:flex;gap:.5rem;margin-bottom:.3rem"><input type="text" name="env_key[]" class="ec2-input" placeholder="KEY" style="flex:1"><input type="text" name="env_val[]" class="ec2-input" placeholder="value" style="flex:1"><button type="button" class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="this.parentElement.remove()" style="font-size:.72rem">X</button></div>';
    } else if (type === 'vols') {
        row = '<div style="display:flex;gap:.5rem;margin-bottom:.3rem"><input type="text" name="vol_host[]" class="ec2-input" placeholder="Host path or volume" style="flex:1"><input type="text" name="vol_container[]" class="ec2-input" placeholder="Container path" style="flex:1"><button type="button" class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="this.parentElement.remove()" style="font-size:.72rem">X</button></div>';
    }
    container.insertAdjacentHTML('beforeend', row);
}

/* ── Container logs modal ── */
function showLogs(cid, name) {
    document.getElementById('logs-modal').style.display = 'flex';
    document.getElementById('logs-modal-title').textContent = 'Logs: ' + name;
    document.getElementById('logs-modal-body').textContent = 'Loading...';
    fetch('?action=logs&container_id=' + encodeURIComponent(cid) + '&server=<?= h($cur_server) ?>', {credentials: 'same-origin'})
        .then(function(r) { return r.text(); })
        .catch(function() { return 'Failed to fetch logs'; })
        .then(function(text) {
            /* Try to extract logs from agent directly */
            document.getElementById('logs-modal-body').textContent = text || 'No log output';
        });
    /* Also try direct agent call */
    fetch('https://<?= h($server_ip) ?>:9590/containers/' + encodeURIComponent(cid) + '/logs', {
        headers: {'X-Agent-Token': 'DUMMY_STACKSMITH_APP_KEY_SET_VIA_VAULT'},
        mode: 'cors'
    }).then(function(r) { return r.json(); }).then(function(d) {
        document.getElementById('logs-modal-body').textContent = d.logs || d.output || d.stdout || JSON.stringify(d, null, 2);
    }).catch(function() { /* fallback already set */ });
}

/* ── Registry search ── */
function searchRegistry() {
    var term = document.getElementById('registry-search-input').value.trim();
    if (!term) return;
    document.getElementById('registry-results').innerHTML = '<div class="ec2-loading">Searching...</div>';
    fetch('https://<?= h($server_ip) ?>:9590/images/search?term=' + encodeURIComponent(term), {
        headers: {'X-Agent-Token': 'DUMMY_STACKSMITH_APP_KEY_SET_VIA_VAULT'},
        mode: 'cors'
    }).then(function(r) { return r.json(); }).then(function(d) {
        var results = d.results || d.images || d || [];
        if (!Array.isArray(results) || results.length === 0) {
            document.getElementById('registry-results').innerHTML = '<div class="ec2-empty"><p>No results found for "' + ssFmt.esc(term) + '"</p></div>';
            return;
        }
        var h = '<div class="ec2-grid-container"><table class="ec2-grid"><thead><tr><th>Name</th><th>Description</th><th>Stars</th><th>Official</th><th>Actions</th></tr></thead><tbody>';
        results.forEach(function(r) {
            h += '<tr><td style="font-weight:600">' + ssFmt.esc(r.name || r.Name || '') + '</td>';
            h += '<td style="font-size:.78rem;max-width:300px;overflow:hidden;text-overflow:ellipsis">' + ssFmt.esc((r.description || r.Description || '').substring(0, 120)) + '</td>';
            h += '<td>' + (r.star_count || r.stars || 0) + '</td>';
            h += '<td>' + (r.is_official || r.official ? '<span class="badge badge-green">Yes</span>' : '—') + '</td>';
            h += '<td><form method="post" style="display:inline"><input type="hidden" name="server" value="<?= h($cur_server) ?>"><input type="hidden" name="action" value="pull_image"><input type="hidden" name="image" value="' + ssFmt.esc(r.name || r.Name || '') + '"><button type="submit" class="ec2-btn ec2-btn-sm ec2-btn-primary" style="font-size:.72rem">Pull</button></form></td></tr>';
        });
        h += '</tbody></table></div>';
        document.getElementById('registry-results').innerHTML = h;
    }).catch(function(e) {
        document.getElementById('registry-results').innerHTML = '<div class="ec2-empty"><p>Search failed: ' + ssFmt.esc(e.message) + '</p></div>';
    });
}

/* ── Auto-refresh containers every 15s ── */
var ccAutoRefresh = setInterval(function() {
    var activeTab = document.querySelector('.tab.active');
    if (activeTab && activeTab.dataset.t === 'containers') {
        /* Soft reload via fetch to avoid full page reload flicker */
    }
}, 15000);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

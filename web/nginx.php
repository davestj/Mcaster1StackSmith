<?php
$page_id = 'nginx'; $page_title = 'Reverse Proxy';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

/* ── Inline API handler ── */
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    switch ($_GET['api']) {
        case 'reload':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                echo json_encode(['ok' => false, 'error' => 'POST required']);
                break;
            }
            $out = shell_exec("systemctl reload nginx 2>&1");
            $check = trim(shell_exec("systemctl is-active nginx 2>/dev/null") ?? '');
            if ($check === 'active') {
                echo json_encode(['ok' => true, 'output' => trim($out ?? '')]);
            } else {
                echo json_encode(['ok' => false, 'error' => trim($out ?? 'Reload failed')]);
            }
            break;
        default:
            echo json_encode(['ok' => false, 'error' => 'Unknown API action']);
    }
    return;
}

/* ── Gather nginx data ── */
$status      = trim(shell_exec("systemctl is-active nginx 2>/dev/null") ?? 'unknown');
$version_raw = trim(shell_exec("nginx -V 2>&1") ?? '');
$version     = '';
if (preg_match('/nginx\/[\d.]+/', $version_raw, $vm)) $version = $vm[0];

$config_test = trim(shell_exec("nginx -t 2>&1") ?? '');
$config_ok   = (strpos($config_test, 'successful') !== false);

/* ── Parse modules from nginx -V ── */
$modules = [];
if (preg_match_all('/--with-(\S+)/', $version_raw, $mm)) $modules = $mm[1];

/* ── Sites ── */
$sites_enabled  = glob("/etc/nginx/sites-enabled/*")  ?: [];
$sites_available = glob("/etc/nginx/sites-available/*") ?: [];

/* ── Active listeners ── */
$listeners_raw = trim(shell_exec("ss -tlnp 2>/dev/null | grep nginx") ?? '');

/* ── Parse each site config ── */
function parse_nginx_site(string $path): array {
    $content = @file_get_contents($path);
    if (!$content) return ['file' => basename($path), 'server_names' => [], 'listen' => [], 'ssl_certs' => [], 'backends' => [], 'locations' => [], 'upstreams' => []];

    $names = [];
    if (preg_match_all('/server_name\s+([^;]+);/', $content, $m)) {
        foreach ($m[1] as $n) $names = array_merge($names, preg_split('/\s+/', trim($n)));
    }
    $names = array_unique(array_filter($names));

    $listen = [];
    if (preg_match_all('/listen\s+([^;]+);/', $content, $m)) {
        foreach ($m[1] as $l) $listen[] = trim($l);
    }
    $listen = array_unique($listen);

    $ssl_certs = [];
    if (preg_match_all('/ssl_certificate\s+([^;]+);/', $content, $m)) {
        foreach ($m[1] as $c) $ssl_certs[] = trim($c);
    }
    $ssl_certs = array_unique($ssl_certs);

    $backends = [];
    if (preg_match_all('/proxy_pass\s+([^;]+);/', $content, $m)) {
        foreach ($m[1] as $b) $backends[] = trim($b);
    }
    $backends = array_unique($backends);

    $locations = [];
    if (preg_match_all('/location\s+([^\{]+)\{/', $content, $m)) {
        foreach ($m[1] as $loc) $locations[] = trim($loc);
    }

    $upstreams = [];
    if (preg_match_all('/upstream\s+(\S+)\s*\{([^}]+)\}/s', $content, $m, PREG_SET_ORDER)) {
        foreach ($m as $u) {
            $servers = [];
            if (preg_match_all('/server\s+([^;]+);/', $u[2], $sm)) {
                $servers = array_map('trim', $sm[1]);
            }
            $method = 'round-robin';
            if (strpos($u[2], 'least_conn') !== false) $method = 'least_conn';
            elseif (strpos($u[2], 'ip_hash') !== false) $method = 'ip_hash';
            elseif (strpos($u[2], 'hash') !== false) $method = 'hash';
            $upstreams[] = ['name' => trim($u[1]), 'servers' => $servers, 'method' => $method];
        }
    }

    return [
        'file'         => basename($path),
        'path'         => $path,
        'server_names' => $names,
        'listen'       => $listen,
        'ssl_certs'    => $ssl_certs,
        'backends'     => $backends,
        'locations'    => $locations,
        'upstreams'    => $upstreams,
    ];
}

$parsed_enabled  = array_map('parse_nginx_site', $sites_enabled);
$parsed_available = array_map('parse_nginx_site', $sites_available);

/* ── Build combined site list (available sites, noting which are enabled) ── */
$enabled_basenames = array_map('basename', $sites_enabled);
$all_sites = [];
foreach ($parsed_available as $site) {
    $site['enabled'] = in_array($site['file'], $enabled_basenames);
    $all_sites[] = $site;
}
// Add enabled sites that aren't in sites-available (direct symlinks etc.)
foreach ($parsed_enabled as $site) {
    $found = false;
    foreach ($all_sites as $s) { if ($s['file'] === $site['file']) { $found = true; break; } }
    if (!$found) {
        $site['enabled'] = true;
        $all_sites[] = $site;
    }
}
usort($all_sites, fn($a, $b) => ($b['enabled'] <=> $a['enabled']) ?: strcasecmp($a['file'], $b['file']));

/* ── Collect all upstreams across all configs ── */
$all_upstreams = [];
foreach (array_merge($parsed_enabled, $parsed_available) as $site) {
    foreach ($site['upstreams'] as $u) {
        $all_upstreams[$u['name']] = $u;
    }
}

/* ── Collect unique SSL certificates ── */
$ssl_certs_all = [];
foreach ($parsed_enabled as $site) {
    foreach ($site['ssl_certs'] as $cert_path) {
        if (isset($ssl_certs_all[$cert_path])) continue;
        $cert_info = ['path' => $cert_path, 'domain' => '', 'issuer' => '', 'expiry' => '', 'days_left' => null, 'sites' => []];
        $openssl = shell_exec("openssl x509 -in " . escapeshellarg($cert_path) . " -noout -subject -issuer -enddate 2>/dev/null");
        if ($openssl) {
            if (preg_match('/subject\s*=.*?CN\s*=\s*([^\n\/]+)/', $openssl, $sm)) $cert_info['domain'] = trim($sm[1]);
            if (preg_match('/issuer\s*=.*?CN\s*=\s*([^\n\/]+)/', $openssl, $im)) $cert_info['issuer'] = trim($im[1]);
            if (preg_match('/notAfter\s*=\s*(.+)/', $openssl, $em)) {
                $exp = strtotime(trim($em[1]));
                if ($exp) {
                    $cert_info['expiry'] = date('Y-m-d', $exp);
                    $cert_info['days_left'] = max(0, (int) round(($exp - time()) / 86400));
                }
            }
        }
        $ssl_certs_all[$cert_path] = $cert_info;
    }
}
// Map certs to sites
foreach ($parsed_enabled as $site) {
    foreach ($site['ssl_certs'] as $cert_path) {
        if (isset($ssl_certs_all[$cert_path])) {
            $ssl_certs_all[$cert_path]['sites'][] = $site['file'];
        }
    }
}
$ssl_count = count($ssl_certs_all);

/* ── Access / error logs ── */
$access_log = trim(shell_exec("tail -50 /var/log/nginx/access.log 2>/dev/null") ?? '');
$error_log  = trim(shell_exec("tail -20 /var/log/nginx/error.log 2>/dev/null") ?? '');
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-networking.php'; ?>
<main class="ec2-main" style="padding:1rem">

<div class="page-header">
    <h1>Reverse Proxy (nginx)</h1>
    <p><?= h($version) ?> — <?= count($sites_enabled) ?> sites enabled, <?= count($sites_available) ?> available</p>
</div>

<!-- ── Stat Cards ── -->
<div class="grid-4" style="margin-bottom:1.5rem">
    <div class="stat-card">
        <div class="stat-value"><span class="badge <?= $status === 'active' ? 'badge-green' : 'badge-red' ?>" style="font-size:1rem"><?= h(ucfirst($status)) ?></span></div>
        <div class="stat-label">nginx Status</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= count($sites_enabled) ?></div>
        <div class="stat-label">Active Sites</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= count($sites_available) ?></div>
        <div class="stat-label">Available Sites</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= $ssl_count ?></div>
        <div class="stat-label">SSL Certificates</div>
    </div>
</div>

<!-- ── Tabs ── -->
<div class="tabs">
    <button class="tab active" onclick="showNginxTab('sites')">Sites</button>
    <button class="tab" onclick="showNginxTab('upstreams')">Upstreams</button>
    <button class="tab" onclick="showNginxTab('ssl')">SSL Certificates</button>
    <button class="tab" onclick="showNginxTab('configtest')">Config Test</button>
    <button class="tab" onclick="showNginxTab('logs')">Access Log</button>
</div>

<!-- ══════════════════════════════════════════════════════════
     TAB 1: Sites
     ══════════════════════════════════════════════════════════ -->
<div class="card nginx-tab active" id="nginxtab-sites">
    <div class="card-header">Site Configurations</div>
    <table>
        <tr>
            <th>Config File</th>
            <th>Server Names</th>
            <th>Listen Ports</th>
            <th>SSL</th>
            <th>Proxy Backends</th>
            <th>Locations</th>
            <th>Status</th>
        </tr>
        <?php if (empty($all_sites)): ?>
        <tr><td colspan="7" style="text-align:center;color:var(--text-secondary);padding:2rem">No site configurations found</td></tr>
        <?php else: foreach ($all_sites as $site): ?>
        <tr>
            <td><code><?= h($site['file']) ?></code></td>
            <td>
                <?php if (empty($site['server_names'])): ?>
                    <span style="color:var(--text-light)">—</span>
                <?php else: ?>
                    <?php foreach ($site['server_names'] as $sn): ?>
                        <span class="badge" style="margin:1px;font-size:.72rem"><?= h($sn) ?></span>
                    <?php endforeach; ?>
                <?php endif; ?>
            </td>
            <td>
                <?php if (empty($site['listen'])): ?>
                    <span style="color:var(--text-light)">—</span>
                <?php else: ?>
                    <?php foreach ($site['listen'] as $l): ?>
                        <code style="display:inline-block;margin:1px;font-size:.75rem"><?= h($l) ?></code>
                    <?php endforeach; ?>
                <?php endif; ?>
            </td>
            <td>
                <?php if (!empty($site['ssl_certs'])): ?>
                    <span class="badge badge-green" style="font-size:.72rem">SSL</span>
                <?php else: ?>
                    <span style="color:var(--text-light);font-size:.78rem">No</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if (empty($site['backends'])): ?>
                    <span style="color:var(--text-light)">—</span>
                <?php else: ?>
                    <?php foreach ($site['backends'] as $b): ?>
                        <code style="display:block;font-size:.72rem;margin:1px"><?= h($b) ?></code>
                    <?php endforeach; ?>
                <?php endif; ?>
            </td>
            <td style="font-size:.75rem">
                <?php if (empty($site['locations'])): ?>
                    <span style="color:var(--text-light)">—</span>
                <?php else: ?>
                    <?= h(implode(', ', array_slice($site['locations'], 0, 5))) ?>
                    <?php if (count($site['locations']) > 5): ?>
                        <span style="color:var(--text-secondary)">+<?= count($site['locations']) - 5 ?> more</span>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($site['enabled']): ?>
                    <span class="badge badge-green">Enabled</span>
                <?php else: ?>
                    <span class="badge" style="background:var(--bg-accent);color:var(--text-secondary)">Disabled</span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; endif; ?>
    </table>
</div>

<!-- ══════════════════════════════════════════════════════════
     TAB 2: Upstreams
     ══════════════════════════════════════════════════════════ -->
<div class="card nginx-tab" id="nginxtab-upstreams">
    <div class="card-header">Upstream Backends</div>
    <?php if (empty($all_upstreams)): ?>
        <p style="padding:1.5rem;text-align:center;color:var(--text-secondary)">No upstream blocks found in site configurations.</p>
    <?php else: ?>
    <table>
        <tr><th>Upstream Name</th><th>Backend Servers</th><th>Method</th></tr>
        <?php foreach ($all_upstreams as $u): ?>
        <tr>
            <td><strong><?= h($u['name']) ?></strong></td>
            <td>
                <?php foreach ($u['servers'] as $srv): ?>
                    <code style="display:block;font-size:.78rem;margin:1px 0"><?= h($srv) ?></code>
                <?php endforeach; ?>
            </td>
            <td>
                <?php
                $method_badge = 'badge';
                if ($u['method'] === 'least_conn') $method_badge = 'badge badge-blue';
                elseif ($u['method'] === 'ip_hash') $method_badge = 'badge badge-amber';
                else $method_badge = 'badge badge-green';
                ?>
                <span class="<?= $method_badge ?>"><?= h($u['method']) ?></span>
            </td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>
</div>

<!-- ══════════════════════════════════════════════════════════
     TAB 3: SSL Certificates
     ══════════════════════════════════════════════════════════ -->
<div class="card nginx-tab" id="nginxtab-ssl">
    <div class="card-header">SSL Certificates</div>
    <?php if (empty($ssl_certs_all)): ?>
        <p style="padding:1.5rem;text-align:center;color:var(--text-secondary)">No SSL certificates referenced in enabled site configurations.</p>
    <?php else: ?>
    <table>
        <tr><th>Domain (CN)</th><th>Certificate Path</th><th>Issuer</th><th>Expires</th><th>Days Left</th><th>Used By</th></tr>
        <?php foreach ($ssl_certs_all as $cert):
            $days = $cert['days_left'];
            if ($days === null) {
                $dc = '';
                $days_display = '—';
            } elseif ($days > 30) {
                $dc = 'badge-green';
                $days_display = $days . 'd';
            } elseif ($days >= 7) {
                $dc = 'badge-amber';
                $days_display = $days . 'd';
            } else {
                $dc = 'badge-red';
                $days_display = $days . 'd';
            }
        ?>
        <tr>
            <td><strong><?= h($cert['domain'] ?: '(unknown)') ?></strong></td>
            <td><code style="font-size:.72rem"><?= h($cert['path']) ?></code></td>
            <td style="font-size:.78rem"><?= h($cert['issuer'] ?: '—') ?></td>
            <td><?= h($cert['expiry'] ?: '—') ?></td>
            <td>
                <?php if ($dc): ?>
                    <span class="badge <?= $dc ?>"><?= h($days_display) ?></span>
                <?php else: ?>
                    <span style="color:var(--text-light)">—</span>
                <?php endif; ?>
            </td>
            <td style="font-size:.75rem"><?= h(implode(', ', array_unique($cert['sites']))) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>
</div>

<!-- ══════════════════════════════════════════════════════════
     TAB 4: Config Test
     ══════════════════════════════════════════════════════════ -->
<div class="card nginx-tab" id="nginxtab-configtest">
    <div class="card-header">Configuration Test</div>
    <div style="padding:1rem">
        <div style="margin-bottom:1rem">
            <span class="badge <?= $config_ok ? 'badge-green' : 'badge-red' ?>" style="font-size:.9rem;padding:.4rem .8rem">
                <?= $config_ok ? 'Configuration OK' : 'Configuration Error' ?>
            </span>
        </div>
        <pre style="padding:.8rem;font-size:.78rem;background:var(--bg-accent);border-radius:8px;line-height:1.6;max-height:400px;overflow:auto;color:<?= $config_ok ? 'var(--text-primary)' : '#ef4444' ?>"><?= h($config_test ?: 'Unable to run nginx -t') ?></pre>

        <!-- Modules list -->
        <?php if (!empty($modules)): ?>
        <h3 style="margin:1.5rem 0 .5rem;font-size:.88rem;color:var(--text-secondary)">Compiled Modules (<?= count($modules) ?>)</h3>
        <div style="display:flex;flex-wrap:wrap;gap:.35rem">
            <?php foreach ($modules as $mod): ?>
                <span class="badge" style="font-size:.68rem"><?= h($mod) ?></span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Listeners -->
        <?php if ($listeners_raw): ?>
        <h3 style="margin:1.5rem 0 .5rem;font-size:.88rem;color:var(--text-secondary)">Active Listeners</h3>
        <pre style="padding:.8rem;font-size:.78rem;background:var(--bg-accent);border-radius:8px;line-height:1.6;max-height:250px;overflow:auto"><?= h($listeners_raw) ?></pre>
        <?php endif; ?>

        <!-- Reload button -->
        <div style="margin-top:1.5rem;padding-top:1rem;border-top:1px solid var(--border-light)">
            <button class="btn btn-primary" id="nginx-reload-btn" onclick="reloadNginx()" style="font-size:.82rem">
                Reload nginx
            </button>
            <span id="nginx-reload-status" style="margin-left:.75rem;font-size:.82rem"></span>
        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════
     TAB 5: Access Log
     ══════════════════════════════════════════════════════════ -->
<div class="card nginx-tab" id="nginxtab-logs">
    <div class="card-header">Logs</div>
    <div style="padding:1rem">
        <h3 style="margin:0 0 .5rem;font-size:.88rem;color:var(--text-secondary)">Access Log <span style="font-weight:400;font-size:.75rem;color:var(--text-light)">/var/log/nginx/access.log (last 50 lines)</span></h3>
        <pre style="padding:.8rem;font-size:.72rem;background:var(--bg-accent);border-radius:8px;line-height:1.5;max-height:400px;overflow:auto"><?= h($access_log ?: 'No access log entries found or file not readable.') ?></pre>

        <h3 style="margin:1.5rem 0 .5rem;font-size:.88rem;color:#ef4444">Error Log <span style="font-weight:400;font-size:.75rem;color:var(--text-light)">/var/log/nginx/error.log (last 20 lines)</span></h3>
        <pre style="padding:.8rem;font-size:.72rem;background:rgba(239,68,68,.05);border:1px solid rgba(239,68,68,.15);border-radius:8px;line-height:1.5;max-height:300px;overflow:auto;color:#ef4444"><?= h($error_log ?: 'No error log entries found or file not readable.') ?></pre>
    </div>
</div>

<!-- ── Tab switching + reload logic ── -->
<style>
.nginx-tab { display:none; }
.nginx-tab.active { display:block; }
</style>
<script>
function showNginxTab(id) {
    document.querySelectorAll('.nginx-tab').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.tabs .tab').forEach(t => t.classList.remove('active'));
    document.getElementById('nginxtab-' + id)?.classList.add('active');
    event.target.classList.add('active');
}

function reloadNginx() {
    const btn = document.getElementById('nginx-reload-btn');
    const status = document.getElementById('nginx-reload-status');
    if (!confirm('Reload nginx configuration? Active connections will not be dropped.')) return;
    btn.disabled = true;
    btn.textContent = 'Reloading...';
    status.textContent = '';
    fetch(window.location.pathname + '?api=reload', { method: 'POST', credentials: 'same-origin' })
        .then(r => r.json())
        .then(data => {
            if (data.ok) {
                status.innerHTML = '<span style="color:#22c55e">Reload successful.</span>';
            } else {
                status.innerHTML = '<span style="color:#ef4444">Reload failed: ' + (data.error || 'unknown error') + '</span>';
            }
        })
        .catch(err => {
            status.innerHTML = '<span style="color:#ef4444">Request failed: ' + err.message + '</span>';
        })
        .finally(() => {
            btn.disabled = false;
            btn.textContent = 'Reload nginx';
        });
}
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

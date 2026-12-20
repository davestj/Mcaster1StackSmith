<?php
$page_id = 'cloud-sites'; $page_title = 'Websites';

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

    if ($action === 'toggle_site') {
        $site   = trim($_POST['site'] ?? '');
        $enable = $_POST['enable'] ?? '1';
        if ($site) {
            $endpoint = $enable === '1' ? '/nginx/site/enable' : '/nginx/site/disable';
            $result = cloudAgent($cur_server, $endpoint, 'POST', ['site' => $site]);
            if ($result && !isset($result['error'])) {
                $action_msg = ($enable === '1' ? 'Enabled' : 'Disabled') . ": $site";
            } else {
                $action_err = $result['error'] ?? 'Failed to toggle site';
            }
        }
    } elseif ($action === 'delete_site') {
        $site = trim($_POST['site'] ?? '');
        $confirm = trim($_POST['confirm_domain'] ?? '');
        if ($site && $site === $confirm) {
            $result = cloudAgent($cur_server, '/nginx/site/delete', 'POST', ['site' => $site]);
            if ($result && !isset($result['error'])) {
                $action_msg = "Site deleted: $site";
            } else {
                $action_err = $result['error'] ?? 'Failed to delete site';
            }
        } else {
            $action_err = 'Domain confirmation does not match';
        }
    } elseif ($action === 'create_site') {
        $domain   = trim($_POST['domain'] ?? '');
        $docroot  = trim($_POST['docroot'] ?? '');
        $ssl      = isset($_POST['ssl']);
        $php      = isset($_POST['php']);
        $hsts     = isset($_POST['hsts']);
        $xframe   = isset($_POST['xframe']);
        $xcontent = isset($_POST['xcontent']);
        $xss      = isset($_POST['xss']);
        $proxy    = trim($_POST['proxy_pass'] ?? '');
        if ($domain) {
            $body = [
                'domain'     => $domain,
                'docroot'    => $docroot ?: "/var/www/$domain/html",
                'ssl'        => $ssl,
                'php'        => $php,
                'proxy_pass' => $proxy ?: null,
                'headers'    => [
                    'hsts'            => $hsts,
                    'x_frame_options' => $xframe,
                    'x_content_type'  => $xcontent,
                    'xss_protection'  => $xss,
                ],
            ];
            $result = cloudAgent($cur_server, '/nginx/site/create', 'POST', $body);
            if ($result && !isset($result['error'])) {
                $action_msg = "Site created: $domain";
            } else {
                $action_err = $result['error'] ?? 'Failed to create site';
            }
        } else {
            $action_err = 'Domain name is required';
        }
    } elseif ($action === 'save_config') {
        $site   = trim($_POST['site'] ?? '');
        $config = $_POST['config'] ?? '';
        if ($site && $config) {
            $result = cloudAgent($cur_server, '/nginx/site/config', 'POST', [
                'site'   => $site,
                'config' => $config,
            ]);
            if ($result && !isset($result['error'])) {
                $action_msg = "Config saved for: $site";
            } else {
                $action_err = $result['error'] ?? 'Failed to save config (nginx -t may have failed)';
            }
        }
    } elseif ($action === 'reload_nginx') {
        $result = cloudAgent($cur_server, '/nginx/reload', 'POST');
        if ($result && !isset($result['error'])) {
            $action_msg = 'Nginx reloaded successfully';
        } else {
            $action_err = $result['error'] ?? 'Failed to reload nginx';
        }
    } elseif ($action === 'renew_cert') {
        $domain = trim($_POST['domain'] ?? '');
        if ($domain) {
            $result = cloudAgent($cur_server, '/ssl/renew', 'POST', ['domain' => $domain]);
            if ($result && !isset($result['error'])) {
                $action_msg = "Certificate renewed for: $domain";
            } else {
                $action_err = $result['error'] ?? 'Failed to renew certificate';
            }
        }
    } elseif ($action === 'issue_cert') {
        $domain = trim($_POST['domain'] ?? '');
        if ($domain) {
            $result = cloudAgent($cur_server, '/ssl/issue', 'POST', ['domain' => $domain]);
            if ($result && !isset($result['error'])) {
                $action_msg = "Certificate issued for: $domain";
            } else {
                $action_err = $result['error'] ?? 'Failed to issue certificate';
            }
        }
    }
}

/* ── Normal page render ── */
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/cloud-agent.php';
if (!isset(CLOUD_AGENT_SERVERS[$cur_server])) $cur_server = 'us-west';

/* ── Fetch site data from agent ── */
$nginx_sites = cloudAgent($cur_server, '/nginx/sites');
$hosting_sites = cloudAgent($cur_server, '/hosting/sites');
$ssl_certs   = cloudAgent($cur_server, '/ssl/certs');

/* Merge nginx and hosting data */
$sites = [];
if ($nginx_sites) {
    $raw = $nginx_sites['sites'] ?? (is_array($nginx_sites) && !isset($nginx_sites['error']) ? $nginx_sites : []);
    foreach ($raw as $s) {
        $domain = is_array($s) ? ($s['domain'] ?? $s['server_name'] ?? $s['name'] ?? '') : $s;
        $sites[$domain] = is_array($s) ? $s : ['domain' => $domain];
    }
}
if ($hosting_sites) {
    $raw = $hosting_sites['sites'] ?? (is_array($hosting_sites) && !isset($hosting_sites['error']) ? $hosting_sites : []);
    foreach ($raw as $s) {
        $domain = is_array($s) ? ($s['domain'] ?? $s['name'] ?? '') : $s;
        if (!isset($sites[$domain])) {
            $sites[$domain] = is_array($s) ? $s : ['domain' => $domain];
        } else {
            if (is_array($s)) $sites[$domain] = array_merge($sites[$domain], $s);
        }
    }
}
ksort($sites);

$certs = [];
if ($ssl_certs) {
    $certs = $ssl_certs['certs'] ?? $ssl_certs['certificates'] ?? (is_array($ssl_certs) && !isset($ssl_certs['error']) ? $ssl_certs : []);
}

$total_sites  = count($sites);
$ssl_count    = count(array_filter($sites, fn($s) => !empty($s['ssl']) || !empty($s['ssl_enabled'])));
$server_ip    = CLOUD_AGENT_SERVERS[$cur_server] ?? $cur_server;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<!-- Page header -->
<div class="page-header">
    <h1>Websites</h1>
    <p>Nginx site management on <?= h(strtoupper($cur_server)) ?> (<?= h($server_ip) ?>)</p>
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
        <div class="stat-value"><?= $total_sites ?></div>
        <div class="stat-label">Total Sites</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="-webkit-text-fill-color:var(--dnas-green)"><?= $ssl_count ?></div>
        <div class="stat-label">SSL Enabled</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= count($certs) ?></div>
        <div class="stat-label">Certificates</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="font-size:1rem">
            <span class="badge badge-blue"><?= h(strtoupper($cur_server)) ?></span>
        </div>
        <div class="stat-label">Active Server</div>
    </div>
</div>

<!-- Tabs -->
<div class="tabs">
    <button class="tab active" data-t="sites">Sites Overview</button>
    <button class="tab" data-t="create">Create Site</button>
    <button class="tab" data-t="config">Config Editor</button>
    <button class="tab" data-t="ssl">SSL</button>
    <button class="tab" data-t="access-logs">Access Logs</button>
    <button class="tab" data-t="error-logs">Error Logs</button>
</div>

<!-- ═══ TAB: Sites Overview ═══ -->
<div class="tab-content active" id="t-sites">
    <!-- Filter -->
    <div class="ec2-filter-bar" style="margin-bottom:.75rem">
        <input type="text" class="ec2-filter-input" id="site-filter" placeholder="Filter sites by domain..." oninput="filterSites()">
    </div>

    <div class="card">
        <div class="card-header">
            <span>Sites <span style="font-weight:400;color:var(--text-light);font-size:.8rem">(<?= $total_sites ?>)</span></span>
            <button class="ec2-btn ec2-btn-sm" onclick="location.reload()">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6"/><path d="M1 20v-6h6"/><path d="M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/></svg>
                Refresh
            </button>
        </div>
        <?php if ($total_sites > 0): ?>
        <div class="ec2-grid-container">
            <table class="ec2-grid">
                <thead>
                    <tr>
                        <th>Domain</th>
                        <th>Listen</th>
                        <th>SSL</th>
                        <th>Document Root</th>
                        <th>Disk Usage</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($sites as $domain => $s):
                    $sdomain  = $s['domain'] ?? $s['server_name'] ?? $domain;
                    $slisten  = $s['listen'] ?? $s['ports'] ?? '80';
                    if (is_array($slisten)) $slisten = implode(', ', $slisten);
                    $sssl     = !empty($s['ssl']) || !empty($s['ssl_enabled']);
                    $sdocroot = $s['root'] ?? $s['docroot'] ?? $s['document_root'] ?? '—';
                    $sdisk    = $s['disk_usage'] ?? $s['size'] ?? '—';
                    $senabled = $s['enabled'] ?? true;
                ?>
                    <tr class="site-row" data-search="<?= h(strtolower($sdomain)) ?>">
                        <td>
                            <a href="https://<?= h($sdomain) ?>" target="_blank" rel="noopener" style="font-weight:600">
                                <?= h($sdomain) ?>
                                <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:middle;margin-left:.2rem;opacity:.5"><path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
                            </a>
                        </td>
                        <td><code style="font-size:.75rem"><?= h($slisten) ?></code></td>
                        <td>
                            <?php if ($sssl): ?>
                                <span class="badge badge-green">SSL</span>
                            <?php else: ?>
                                <span class="badge" style="background:#e2e8f0;color:#64748b">None</span>
                            <?php endif; ?>
                        </td>
                        <td><code style="font-size:.72rem;color:var(--text-secondary)"><?= h($sdocroot) ?></code></td>
                        <td style="font-size:.78rem"><?= h($sdisk) ?></td>
                        <td style="white-space:nowrap">
                            <form method="post" style="display:inline">
                                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                                <input type="hidden" name="action" value="toggle_site">
                                <input type="hidden" name="site" value="<?= h($sdomain) ?>">
                                <input type="hidden" name="enable" value="<?= $senabled ? '0' : '1' ?>">
                                <button type="submit" class="ec2-btn ec2-btn-sm" style="font-size:.72rem">
                                    <?= $senabled ? 'Disable' : 'Enable' ?>
                                </button>
                            </form>
                            <button class="ec2-btn ec2-btn-sm" style="font-size:.72rem" onclick="loadSiteConfig('<?= h($sdomain) ?>')">Edit</button>
                            <button class="ec2-btn ec2-btn-sm ec2-btn-danger" style="font-size:.72rem" onclick="deleteSite('<?= h($sdomain) ?>')">Delete</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="ec2-empty"><p>No sites found. Agent may be unreachable.</p></div>
        <?php endif; ?>
    </div>
</div>

<!-- ═══ TAB: Create Site ═══ -->
<div class="tab-content" id="t-create">
    <div class="card">
        <div class="card-header">Create New Site</div>
        <div style="padding:1rem">
            <form method="post" id="create-site-form">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="create_site">

                <!-- Step 1: Domain & Root -->
                <div style="margin-bottom:1rem;padding-bottom:1rem;border-bottom:1px solid var(--border-light)">
                    <h3 style="font-size:.9rem;font-weight:700;margin-bottom:.75rem;color:var(--text-primary)">1. Domain &amp; Document Root</h3>
                    <div class="ec2-form-row-3">
                        <div>
                            <label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:.3rem">Domain Name *</label>
                            <input type="text" name="domain" id="cs-domain" class="ec2-input" placeholder="example.com" required oninput="updatePreview()">
                        </div>
                        <div>
                            <label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:.3rem">Document Root</label>
                            <input type="text" name="docroot" id="cs-docroot" class="ec2-input" placeholder="/var/www/example.com/html">
                        </div>
                        <div>
                            <label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:.3rem">Proxy Pass (optional)</label>
                            <input type="text" name="proxy_pass" class="ec2-input" placeholder="http://127.0.0.1:3000">
                        </div>
                    </div>
                </div>

                <!-- Step 2: Features -->
                <div style="margin-bottom:1rem;padding-bottom:1rem;border-bottom:1px solid var(--border-light)">
                    <h3 style="font-size:.9rem;font-weight:700;margin-bottom:.75rem;color:var(--text-primary)">2. Features</h3>
                    <div style="display:flex;gap:2rem;flex-wrap:wrap">
                        <label style="font-size:.82rem;display:flex;align-items:center;gap:.4rem;cursor:pointer">
                            <input type="checkbox" name="ssl" checked> SSL (Let's Encrypt auto)
                        </label>
                        <label style="font-size:.82rem;display:flex;align-items:center;gap:.4rem;cursor:pointer">
                            <input type="checkbox" name="php" checked> PHP-FPM
                        </label>
                    </div>
                </div>

                <!-- Step 3: Security Headers -->
                <div style="margin-bottom:1rem;padding-bottom:1rem;border-bottom:1px solid var(--border-light)">
                    <h3 style="font-size:.9rem;font-weight:700;margin-bottom:.75rem;color:var(--text-primary)">3. Security Headers</h3>
                    <div style="display:flex;gap:2rem;flex-wrap:wrap">
                        <label style="font-size:.82rem;display:flex;align-items:center;gap:.4rem;cursor:pointer">
                            <input type="checkbox" name="hsts" checked> HSTS (Strict-Transport-Security)
                        </label>
                        <label style="font-size:.82rem;display:flex;align-items:center;gap:.4rem;cursor:pointer">
                            <input type="checkbox" name="xframe" checked> X-Frame-Options
                        </label>
                        <label style="font-size:.82rem;display:flex;align-items:center;gap:.4rem;cursor:pointer">
                            <input type="checkbox" name="xcontent" checked> X-Content-Type-Options
                        </label>
                        <label style="font-size:.82rem;display:flex;align-items:center;gap:.4rem;cursor:pointer">
                            <input type="checkbox" name="xss" checked> X-XSS-Protection
                        </label>
                    </div>
                </div>

                <!-- Step 4: Preview -->
                <div style="margin-bottom:1rem">
                    <h3 style="font-size:.9rem;font-weight:700;margin-bottom:.75rem;color:var(--text-primary)">4. Config Preview</h3>
                    <pre id="config-preview" style="background:var(--bg-tertiary);padding:.8rem;border-radius:6px;font-size:.78rem;line-height:1.6;max-height:300px;overflow:auto">Enter a domain name above to see config preview...</pre>
                </div>

                <div class="ec2-form-actions">
                    <button type="submit" class="ec2-btn ec2-btn-primary">Create Site</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ═══ TAB: Config Editor ═══ -->
<div class="tab-content" id="t-config">
    <div class="card">
        <div class="card-header">
            <span>Nginx Config Editor</span>
            <div style="display:flex;gap:.5rem;align-items:center">
                <select id="config-site-select" class="ec2-input" style="width:auto;min-width:200px" onchange="loadSiteConfig(this.value)">
                    <option value="">-- Select Site --</option>
                    <?php foreach ($sites as $domain => $s): ?>
                        <option value="<?= h($domain) ?>"><?= h($domain) ?></option>
                    <?php endforeach; ?>
                </select>
                <form method="post" style="display:inline">
                    <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                    <input type="hidden" name="action" value="reload_nginx">
                    <button type="submit" class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="return confirm('Reload nginx?')">Reload Nginx</button>
                </form>
            </div>
        </div>
        <div id="config-editor-area" style="padding:1rem">
            <div class="ec2-empty"><p>Select a site above to view and edit its configuration.</p></div>
        </div>
    </div>
</div>

<!-- ═══ TAB: SSL ═══ -->
<div class="tab-content" id="t-ssl">
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">
            <span>Issue New Certificate</span>
        </div>
        <div style="padding:.75rem">
            <form method="post" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="issue_cert">
                <div style="flex:1;min-width:250px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Domain</label>
                    <input type="text" name="domain" class="ec2-input" placeholder="example.com" required>
                </div>
                <button type="submit" class="ec2-btn ec2-btn-primary" onclick="return confirm('Issue a new certificate via Let\\'s Encrypt?')">Issue Certificate</button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <span>SSL Certificates <span style="font-weight:400;color:var(--text-light);font-size:.8rem">(<?= count($certs) ?>)</span></span>
        </div>
        <?php if (count($certs) > 0): ?>
        <div class="ec2-grid-container">
            <table class="ec2-grid">
                <thead>
                    <tr>
                        <th>Domain</th>
                        <th>Issuer</th>
                        <th>Expiry</th>
                        <th>Days Left</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($certs as $c):
                    $cdomain = is_array($c) ? ($c['domain'] ?? $c['name'] ?? '') : $c;
                    $cissuer = is_array($c) ? ($c['issuer'] ?? "Let's Encrypt") : "Let's Encrypt";
                    $cexpiry = is_array($c) ? ($c['expiry'] ?? $c['not_after'] ?? '—') : '—';
                    $cdays   = -1;
                    if (is_array($c) && isset($c['days_remaining'])) {
                        $cdays = (int)$c['days_remaining'];
                    } elseif (is_array($c) && isset($c['days_left'])) {
                        $cdays = (int)$c['days_left'];
                    } elseif ($cexpiry !== '—') {
                        $exp = strtotime($cexpiry);
                        if ($exp) $cdays = (int)floor(($exp - time()) / 86400);
                    }
                    $days_color = '#22c55e';
                    $days_badge = 'badge-green';
                    if ($cdays < 0) { $days_color = 'var(--text-light)'; $days_badge = 'badge-gray'; }
                    elseif ($cdays <= 7) { $days_color = '#ef4444'; $days_badge = 'badge-red'; }
                    elseif ($cdays <= 30) { $days_color = '#f59e0b'; $days_badge = 'badge-amber'; }
                ?>
                    <tr>
                        <td style="font-weight:600"><?= h($cdomain) ?></td>
                        <td style="font-size:.78rem"><?= h($cissuer) ?></td>
                        <td style="font-size:.78rem;color:var(--text-secondary)"><?= h($cexpiry) ?></td>
                        <td>
                            <span style="font-weight:700;color:<?= $days_color ?>"><?= $cdays >= 0 ? $cdays : '—' ?></span>
                        </td>
                        <td>
                            <form method="post" style="display:inline" onsubmit="return confirm('Renew certificate for <?= h($cdomain) ?>?')">
                                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                                <input type="hidden" name="action" value="renew_cert">
                                <input type="hidden" name="domain" value="<?= h($cdomain) ?>">
                                <button type="submit" class="ec2-btn ec2-btn-sm" style="font-size:.72rem">
                                    <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6"/><path d="M1 20v-6h6"/><path d="M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/></svg>
                                    Renew
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="ec2-empty"><p>No certificate data available. Agent may be unreachable.</p></div>
        <?php endif; ?>
    </div>
</div>

<!-- ═══ TAB: Access Logs ═══ -->
<div class="tab-content" id="t-access-logs">
    <div class="card">
        <div class="card-header">
            <span>Access Logs</span>
            <div style="display:flex;gap:.5rem;align-items:center">
                <select id="access-log-site" class="ec2-input" style="width:auto;min-width:200px">
                    <option value="">-- Select Site --</option>
                    <?php foreach ($sites as $domain => $s): ?>
                        <option value="<?= h($domain) ?>"><?= h($domain) ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="loadLogs('access')">Load</button>
                <label style="font-size:.78rem;display:flex;align-items:center;gap:.3rem;cursor:pointer">
                    <input type="checkbox" id="access-auto-refresh"> Auto-refresh
                </label>
            </div>
        </div>
        <div id="access-log-output">
            <div class="ec2-empty"><p>Select a site and click Load to view access logs.</p></div>
        </div>
    </div>
</div>

<!-- ═══ TAB: Error Logs ═══ -->
<div class="tab-content" id="t-error-logs">
    <div class="card">
        <div class="card-header">
            <span>Error Logs</span>
            <div style="display:flex;gap:.5rem;align-items:center">
                <select id="error-log-site" class="ec2-input" style="width:auto;min-width:200px">
                    <option value="">-- Select Site --</option>
                    <?php foreach ($sites as $domain => $s): ?>
                        <option value="<?= h($domain) ?>"><?= h($domain) ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="loadLogs('error')">Load</button>
                <label style="font-size:.78rem;display:flex;align-items:center;gap:.3rem;cursor:pointer">
                    <input type="checkbox" id="error-auto-refresh"> Auto-refresh
                </label>
            </div>
        </div>
        <div id="error-log-output">
            <div class="ec2-empty"><p>Select a site and click Load to view error logs.</p></div>
        </div>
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

/* ── Filter sites ── */
function filterSites() {
    var q = document.getElementById('site-filter').value.toLowerCase();
    document.querySelectorAll('.site-row').forEach(function(row) {
        var text = row.getAttribute('data-search') || '';
        row.style.display = (!q || text.indexOf(q) !== -1) ? '' : 'none';
    });
}

/* ── Delete site with confirmation ── */
function deleteSite(domain) {
    var confirm_name = prompt('Type the domain name to confirm deletion: ' + domain);
    if (confirm_name !== domain) {
        if (confirm_name !== null) ssToast('Domain does not match', 'error');
        return;
    }
    var form = document.createElement('form');
    form.method = 'POST';
    form.innerHTML = '<input name="server" value="<?= h($cur_server) ?>"><input name="action" value="delete_site"><input name="site" value="' + ssFmt.esc(domain) + '"><input name="confirm_domain" value="' + ssFmt.esc(confirm_name) + '">';
    document.body.appendChild(form);
    form.submit();
}

/* ── Config editor ── */
function loadSiteConfig(site) {
    if (!site) return;
    /* Switch to config tab */
    document.querySelectorAll('.tab').forEach(function(x) { x.classList.remove('active'); });
    document.querySelectorAll('.tab-content').forEach(function(x) { x.classList.remove('active'); });
    document.querySelector('[data-t="config"]').classList.add('active');
    document.getElementById('t-config').classList.add('active');

    var sel = document.getElementById('config-site-select');
    if (sel) sel.value = site;

    var area = document.getElementById('config-editor-area');
    area.innerHTML = '<div class="ec2-loading">Loading config for ' + ssFmt.esc(site) + '...</div>';

    fetch('https://<?= h($server_ip) ?>:9590/nginx/site/config?site=' + encodeURIComponent(site), {
        headers: {'X-Agent-Token': 'DUMMY_STACKSMITH_APP_KEY_SET_VIA_VAULT'}
    }).then(function(r) { return r.json(); }).then(function(d) {
        var config = d.config || d.content || '';
        if (!config) {
            area.innerHTML = '<div class="ec2-empty"><p>No config found for ' + ssFmt.esc(site) + '</p></div>';
            return;
        }
        var h = '<div id="config-display"><pre style="background:var(--bg-tertiary);padding:1rem;border-radius:6px;font-size:.78rem;line-height:1.6;max-height:500px;overflow:auto;white-space:pre-wrap">' + ssFmt.esc(config) + '</pre>';
        h += '<div style="margin-top:.5rem;display:flex;gap:.5rem"><button class="ec2-btn ec2-btn-primary" onclick="toggleConfigEdit(\'' + ssFmt.esc(site) + '\')">Edit</button></div></div>';
        h += '<div id="config-edit" style="display:none"><textarea id="config-textarea" class="ec2-input" rows="25" style="font-family:var(--mono);font-size:.78rem;resize:vertical">' + ssFmt.esc(config) + '</textarea>';
        h += '<div style="margin-top:.5rem;display:flex;gap:.5rem"><button class="ec2-btn ec2-btn-primary" onclick="saveConfig(\'' + ssFmt.esc(site) + '\')">Save &amp; Validate</button><button class="ec2-btn" onclick="toggleConfigEdit(\'' + ssFmt.esc(site) + '\')">Cancel</button></div></div>';
        area.innerHTML = h;
    }).catch(function(e) {
        area.innerHTML = '<div class="ec2-empty"><p>Failed to load config: ' + ssFmt.esc(e.message) + '</p></div>';
    });
}

function toggleConfigEdit(site) {
    var display = document.getElementById('config-display');
    var edit = document.getElementById('config-edit');
    if (display.style.display === 'none') {
        display.style.display = 'block';
        edit.style.display = 'none';
    } else {
        display.style.display = 'none';
        edit.style.display = 'block';
    }
}

function saveConfig(site) {
    var config = document.getElementById('config-textarea').value;
    var form = document.createElement('form');
    form.method = 'POST';
    var sInput = document.createElement('input'); sInput.name = 'server'; sInput.value = '<?= h($cur_server) ?>';
    var aInput = document.createElement('input'); aInput.name = 'action'; aInput.value = 'save_config';
    var nInput = document.createElement('input'); nInput.name = 'site'; nInput.value = site;
    var cInput = document.createElement('textarea'); cInput.name = 'config'; cInput.value = config; cInput.style.display = 'none';
    form.appendChild(sInput); form.appendChild(aInput); form.appendChild(nInput); form.appendChild(cInput);
    document.body.appendChild(form);
    form.submit();
}

/* ── Config preview for create ── */
function updatePreview() {
    var domain = document.getElementById('cs-domain').value.trim();
    if (!domain) {
        document.getElementById('config-preview').textContent = 'Enter a domain name above to see config preview...';
        return;
    }
    var docroot = document.getElementById('cs-docroot').value.trim() || '/var/www/' + domain + '/html';
    var preview = 'server {\n    listen 80;\n    listen [::]:80;\n    server_name ' + domain + ';\n\n    root ' + docroot + ';\n    index index.php index.html;\n\n    location / {\n        try_files $uri $uri/ =404;\n    }\n\n    # SSL will be configured by certbot\n    # PHP-FPM will be added if selected\n    # Security headers will be added based on selection\n}';
    document.getElementById('config-preview').textContent = preview;
}

/* ── Load logs ── */
var logRefreshTimers = {access: null, error: null};

function loadLogs(type) {
    var site = document.getElementById(type + '-log-site').value;
    if (!site) { ssToast('Select a site first', 'error'); return; }

    var output = document.getElementById(type + '-log-output');
    output.innerHTML = '<div class="ec2-loading">Loading ' + type + ' logs...</div>';

    fetch('https://<?= h($server_ip) ?>:9590/nginx/logs/' + encodeURIComponent(site) + '?type=' + type + '&lines=100', {
        headers: {'X-Agent-Token': 'DUMMY_STACKSMITH_APP_KEY_SET_VIA_VAULT'}
    }).then(function(r) { return r.json(); }).then(function(d) {
        var lines = d.logs || d.lines || d.output || '';
        if (Array.isArray(lines)) lines = lines.join('\n');
        if (!lines) {
            output.innerHTML = '<div class="ec2-empty"><p>No ' + type + ' log entries found for ' + ssFmt.esc(site) + '</p></div>';
            return;
        }

        if (type === 'error') {
            /* Highlight error lines red */
            var formatted = lines.split('\n').map(function(line) {
                if (/error|crit|alert|emerg/i.test(line)) {
                    return '<span style="color:#ef4444;font-weight:600">' + ssFmt.esc(line) + '</span>';
                }
                if (/warn/i.test(line)) {
                    return '<span style="color:#f59e0b">' + ssFmt.esc(line) + '</span>';
                }
                return ssFmt.esc(line);
            }).join('\n');
            output.innerHTML = '<pre style="background:var(--bg-tertiary);padding:1rem;border-radius:6px;font-size:.72rem;line-height:1.6;max-height:600px;overflow:auto;white-space:pre-wrap">' + formatted + '</pre>';
        } else {
            output.innerHTML = '<pre style="background:var(--bg-tertiary);padding:1rem;border-radius:6px;font-size:.72rem;line-height:1.6;max-height:600px;overflow:auto;white-space:pre-wrap">' + ssFmt.esc(lines) + '</pre>';
        }
        output.innerHTML += '<p style="font-size:.72rem;color:var(--text-light);padding:.3rem 0">Last 100 lines from ' + ssFmt.esc(site) + ' ' + type + ' log</p>';
    }).catch(function(e) {
        output.innerHTML = '<div class="ec2-empty"><p>Failed to load logs: ' + ssFmt.esc(e.message) + '</p></div>';
    });

    /* Handle auto-refresh */
    var autoCheck = document.getElementById(type + '-auto-refresh');
    if (logRefreshTimers[type]) { clearInterval(logRefreshTimers[type]); logRefreshTimers[type] = null; }
    if (autoCheck && autoCheck.checked) {
        logRefreshTimers[type] = setInterval(function() {
            if (autoCheck.checked) loadLogs(type);
            else { clearInterval(logRefreshTimers[type]); logRefreshTimers[type] = null; }
        }, 10000);
    }
}

/* ── Auto-refresh toggle ── */
['access','error'].forEach(function(type) {
    var cb = document.getElementById(type + '-auto-refresh');
    if (cb) {
        cb.addEventListener('change', function() {
            if (!this.checked && logRefreshTimers[type]) {
                clearInterval(logRefreshTimers[type]);
                logRefreshTimers[type] = null;
            } else if (this.checked) {
                loadLogs(type);
            }
        });
    }
});
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

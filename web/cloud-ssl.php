<?php
$page_id = 'cloud-ssl'; $page_title = 'SSL Certificates';

/* ── POST handler BEFORE header.php ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/config.php';
    require_once __DIR__ . '/app/inc/traits.db.class.php';
    require_once __DIR__ . '/app/inc/auth.php';
    $user = ss_current_user();
    if (!$user) { http_response_code(401); echo json_encode(['error' => 'unauthorized']); exit; }
    require_once __DIR__ . '/app/inc/cloud-agent.php';
    header('Content-Type: application/json');

    if ($_POST['action'] === 'renew') {
        $domain = trim($_POST['domain'] ?? '');
        $server = trim($_POST['server'] ?? '');
        if ($domain && $server) {
            $result = cloudAgent($server, '/ssl/renew', 'POST', ['domain' => $domain]);
            echo json_encode($result ?: ['ok' => false, 'error' => 'Agent unreachable']);
        } else {
            echo json_encode(['ok' => false, 'error' => 'Domain and server required']);
        }
    }
    exit;
}

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

/* ── Domains to check ── */
$domains = [
    'mcaster1.com', 'mcaster1amp.com', 'mediacast.one', 'mediacast1.ai',
    'mediacast.studio', 'audiorealm.net', 'casterclub.com', 'yp.casterclub.com',
    'beyondthehorizonlabs.com', 'bthlcorp.com', 'bthlradio.com', 'stargate-framework.com',
    'constantfarmer.com', 'constantgrower.com', 'generationrockradio.com',
    'lyndenradio.com', 'davestj.com', 'stjohnguitars.com', 'thepriestgame.com', 'webcasteru.com',
];

/* ── Cache: store results for 15 minutes ── */
$cache_file = sys_get_temp_dir() . '/ss_ssl_cache.json';
$cache_ttl  = 900; // 15 minutes
$certs = [];

if (file_exists($cache_file) && (time() - filemtime($cache_file)) < $cache_ttl) {
    $certs = json_decode(file_get_contents($cache_file), true) ?: [];
} else {
    foreach ($domains as $domain) {
        $raw = @shell_exec("echo | openssl s_client -connect " . escapeshellarg($domain) . ":443 -servername " . escapeshellarg($domain) . " 2>/dev/null | openssl x509 -noout -subject -issuer -dates 2>/dev/null");
        $cert = [
            'domain'     => $domain,
            'subject'    => '—',
            'issuer'     => '—',
            'not_before' => '—',
            'not_after'  => '—',
            'days_left'  => -1,
            'status'     => 'error',
        ];
        if ($raw) {
            if (preg_match('/subject\s*=\s*(.+)/i', $raw, $m)) $cert['subject'] = trim($m[1]);
            if (preg_match('/issuer\s*=\s*(.+)/i', $raw, $m)) $cert['issuer'] = trim($m[1]);
            if (preg_match('/notBefore\s*=\s*(.+)/i', $raw, $m)) $cert['not_before'] = trim($m[1]);
            if (preg_match('/notAfter\s*=\s*(.+)/i', $raw, $m)) {
                $cert['not_after'] = trim($m[1]);
                $expiry = strtotime($cert['not_after']);
                if ($expiry) {
                    $cert['days_left'] = (int)floor(($expiry - time()) / 86400);
                    if ($cert['days_left'] < 0) {
                        $cert['status'] = 'expired';
                    } elseif ($cert['days_left'] <= 7) {
                        $cert['status'] = 'critical';
                    } elseif ($cert['days_left'] <= 30) {
                        $cert['status'] = 'warning';
                    } else {
                        $cert['status'] = 'valid';
                    }
                }
            }
        }
        $certs[] = $cert;
    }
    /* Write cache */
    @file_put_contents($cache_file, json_encode($certs));
}

/* ── Compute stats ── */
$total_certs   = count($certs);
$valid_count   = count(array_filter($certs, fn($c) => $c['status'] === 'valid'));
$warning_count = count(array_filter($certs, fn($c) => $c['status'] === 'warning'));
$expired_count = count(array_filter($certs, fn($c) => in_array($c['status'], ['expired', 'critical', 'error'])));

/* ── Sort by days remaining (ascending) ── */
usort($certs, function($a, $b) {
    if ($a['days_left'] === $b['days_left']) return strcasecmp($a['domain'], $b['domain']);
    if ($a['days_left'] < 0) return ($b['days_left'] < 0) ? 0 : 1;
    if ($b['days_left'] < 0) return -1;
    return $a['days_left'] - $b['days_left'];
});

/* ── Helper: short issuer ── */
function ssl_short_issuer(string $issuer): string {
    if (stripos($issuer, "Let's Encrypt") !== false || stripos($issuer, 'R3') !== false || stripos($issuer, 'R10') !== false || stripos($issuer, 'R11') !== false) return "Let's Encrypt";
    if (stripos($issuer, 'DigiCert') !== false) return 'DigiCert';
    if (stripos($issuer, 'Sectigo') !== false) return 'Sectigo';
    if (stripos($issuer, 'Cloudflare') !== false) return 'Cloudflare';
    if (stripos($issuer, 'Google') !== false) return 'Google Trust';
    if (strlen($issuer) > 40) return substr($issuer, 0, 37) . '...';
    return $issuer;
}
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<!-- Page header -->
<div class="page-header">
    <h1>SSL Certificates</h1>
    <p>TLS certificate status for all public-facing domains</p>
</div>

<!-- Stat cards -->
<div class="grid-4" style="margin-bottom:1.25rem">
    <div class="stat-card">
        <div class="stat-value"><?= $total_certs ?></div>
        <div class="stat-label">Total Certificates</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="-webkit-text-fill-color:var(--dnas-green)"><?= $valid_count ?></div>
        <div class="stat-label">Valid</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="-webkit-text-fill-color:#f59e0b"><?= $warning_count ?></div>
        <div class="stat-label">Expiring Soon (&lt;30d)</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="-webkit-text-fill-color:var(--red)"><?= $expired_count ?></div>
        <div class="stat-label">Expired / Error</div>
    </div>
</div>

<!-- Cache info -->
<?php if (file_exists($cache_file)): ?>
<div style="font-size:.72rem;color:var(--text-light);margin-bottom:.75rem;display:flex;justify-content:space-between;align-items:center">
    <span>Results cached at <?= h(date('Y-m-d H:i:s', filemtime($cache_file))) ?> (TTL: 15 min)</span>
    <a href="?refresh=1" class="ec2-btn ec2-btn-sm" onclick="<?php if (file_exists($cache_file)) @unlink($cache_file); ?>">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6"/><path d="M1 20v-6h6"/><path d="M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/></svg>
        Refresh
    </a>
</div>
<?php endif; ?>
<?php
/* If refresh requested, clear cache */
if (isset($_GET['refresh']) && file_exists($cache_file)) {
    @unlink($cache_file);
}
?>

<!-- Certificates table -->
<div class="card">
    <div class="card-header">
        <span>Certificates</span>
    </div>
    <div class="ec2-grid-container">
        <table class="ec2-grid">
            <thead>
                <tr>
                    <th>Domain</th>
                    <th>Issuer</th>
                    <th>Valid From</th>
                    <th>Valid To</th>
                    <th>Days Left</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($certs as $c):
                $days = $c['days_left'];
                if ($c['status'] === 'valid') {
                    $badge_class = 'badge-green';
                    $badge_text  = 'Valid';
                    $days_color  = 'var(--dnas-green)';
                } elseif ($c['status'] === 'warning') {
                    $badge_class = 'badge-amber';
                    $badge_text  = 'Expiring';
                    $days_color  = '#f59e0b';
                } elseif ($c['status'] === 'critical') {
                    $badge_class = 'badge-red';
                    $badge_text  = 'Critical';
                    $days_color  = 'var(--red)';
                } elseif ($c['status'] === 'expired') {
                    $badge_class = 'badge-red';
                    $badge_text  = 'Expired';
                    $days_color  = 'var(--red)';
                } else {
                    $badge_class = 'badge-gray';
                    $badge_text  = 'Error';
                    $days_color  = 'var(--text-light)';
                }
            ?>
                <tr>
                    <td>
                        <a href="https://<?= h($c['domain']) ?>" target="_blank" rel="noopener" style="font-weight:600">
                            <?= h($c['domain']) ?>
                        </a>
                    </td>
                    <td style="font-size:.78rem"><?= h(ssl_short_issuer($c['issuer'])) ?></td>
                    <td style="font-size:.78rem;color:var(--text-secondary)"><?= h($c['not_before']) ?></td>
                    <td style="font-size:.78rem;color:var(--text-secondary)"><?= h($c['not_after']) ?></td>
                    <td>
                        <?php if ($days >= 0): ?>
                            <span style="font-weight:700;color:<?= $days_color ?>"><?= $days ?></span>
                        <?php else: ?>
                            <span style="font-weight:700;color:var(--text-light)">—</span>
                        <?php endif; ?>
                    </td>
                    <td><span class="badge <?= $badge_class ?>"><?= $badge_text ?></span></td>
                    <td>
                        <button class="ec2-btn ec2-btn-sm" style="font-size:.72rem" onclick="renewCert('<?= h($c['domain']) ?>')">
                            <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6"/><path d="M1 20v-6h6"/><path d="M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/></svg>
                            Renew
                        </button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

</main>

<script>
function renewCert(domain) {
    if (!confirm('Run certbot renew for ' + domain + '?\nThis will attempt to renew the SSL certificate.')) return;
    // Real certbot renewal via agent /ssl/renew
    var servers = <?= json_encode(array_map(fn($s) => ['name' => $s['name'], 'ip' => $s['ip'], 'port' => $s['agent_port'] ?? 9590], cloudServers())) ?>;
    var srv = servers[0]; // US-West by default
    fetch('cloud-ssl.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        credentials: 'same-origin',
        body: 'action=renew&domain=' + encodeURIComponent(domain) + '&server=' + encodeURIComponent(srv.ip + ':' + srv.port)
    }).then(function(r) { return r.json(); }).then(function(d) {
        if (d && d.ok) { ssToast('Certificate renewed for ' + domain, 'ok'); location.reload(); }
        else { ssToast(d.error || 'Renewal failed', 'error'); }
    }).catch(function() { ssToast('Network error', 'error'); });
}
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

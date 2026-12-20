<?php
$page_id = 'cloud-monitoring'; $page_title = 'Cloud Monitoring';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/cloud-agent.php';

/* ── Server definitions from database ── */
require_once __DIR__ . '/app/inc/infra-hosts.php';
$servers = array_map(fn($h) => [
    'name'  => $h['name'],
    'agent' => $h['ip'] . ':' . ($h['agent_port'] ?: 9590),
    'ip'    => $h['ip'],
], cloudServers());

/* ── Gather data via agent REST API ── */
$results = [];
foreach ($servers as $s) {
    $profile  = cloudAgent($s['agent'], '/profile');
    $svc_data = cloudAgent($s['agent'], '/services');

    $online   = ($profile !== null);
    $load     = '?';
    $ram_pct  = 0;
    $disk_pct = 0;
    $services = [];

    if ($profile) {
        $load = $profile['load_1m'] ?? ($profile['load'] ?? '?');

        if (isset($profile['ram_total_mb']) && $profile['ram_total_mb'] > 0) {
            $ram_pct = round(($profile['ram_used_mb'] ?? 0) / $profile['ram_total_mb'] * 100);
        } elseif (isset($profile['ram_pct'])) {
            $ram_pct = (int)$profile['ram_pct'];
        }

        $disk_pct = (int)($profile['disk_pct'] ?? 0);
    }

    if ($svc_data) {
        if (isset($svc_data['services'])) {
            foreach ($svc_data['services'] as $svc) {
                $name = $svc['name'] ?? $svc['unit'] ?? '';
                $services[$name] = $svc['status'] ?? $svc['active'] ?? 'unknown';
            }
        } else {
            foreach ($svc_data as $name => $status) {
                if (is_string($status)) $services[$name] = $status;
            }
        }
    }

    $results[] = array_merge($s, [
        'load'     => $load,
        'ram_pct'  => $ram_pct,
        'disk_pct' => $disk_pct,
        'services' => $services,
        'online'   => $online,
    ]);
}
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<div class="page-header">
    <h1>Cloud Monitoring</h1>
    <p>Real-time health checks for public cloud infrastructure</p>
</div>

<div class="grid-4" style="margin-bottom:1rem">
    <div class="stat-card">
        <div class="stat-value"><?= count(array_filter($results, fn($r) => $r['online'])) ?>/<?= count($results) ?></div>
        <div class="stat-label">Servers Online</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= $results ? round(array_sum(array_column($results, 'load')) / count($results), 2) : '?' ?></div>
        <div class="stat-label">Avg Load</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= $results ? round(array_sum(array_column($results, 'ram_pct')) / count($results)) : '?' ?>%</div>
        <div class="stat-label">Avg RAM Usage</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= $results ? round(array_sum(array_column($results, 'disk_pct')) / count($results)) : '?' ?>%</div>
        <div class="stat-label">Avg Disk Usage</div>
    </div>
</div>

<div class="grid-2" style="margin-bottom:1rem">
<?php foreach ($results as $r): ?>
    <div class="card" style="border-left:3px solid <?= $r['online'] ? '#22c55e' : '#ef4444' ?>">
        <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
            <?= h($r['name']) ?> (<?= h($r['ip']) ?>)
            <span class="badge <?= $r['online'] ? 'badge-green' : 'badge-red' ?>"><?= $r['online'] ? 'Online' : 'Offline' ?></span>
        </div>
        <div style="padding:.5rem 1rem">
            <div style="display:flex;gap:2rem;margin-bottom:.8rem">
                <div>
                    <span style="font-size:.72rem;color:var(--text-secondary)">Load</span>
                    <div style="font-size:1.1rem;font-weight:700"><?= h($r['load']) ?></div>
                </div>
                <div style="flex:1">
                    <span style="font-size:.72rem;color:var(--text-secondary)">RAM <?= $r['ram_pct'] ?>%</span>
                    <div style="background:var(--bg-accent);border-radius:4px;height:8px;margin-top:4px">
                        <div style="background:<?= $r['ram_pct'] > 85 ? '#ef4444' : ($r['ram_pct'] > 70 ? '#f59e0b' : '#22c55e') ?>;height:100%;border-radius:4px;width:<?= $r['ram_pct'] ?>%"></div>
                    </div>
                </div>
                <div style="flex:1">
                    <span style="font-size:.72rem;color:var(--text-secondary)">Disk <?= $r['disk_pct'] ?>%</span>
                    <div style="background:var(--bg-accent);border-radius:4px;height:8px;margin-top:4px">
                        <div style="background:<?= $r['disk_pct'] > 85 ? '#ef4444' : ($r['disk_pct'] > 70 ? '#f59e0b' : '#22c55e') ?>;height:100%;border-radius:4px;width:<?= $r['disk_pct'] ?>%"></div>
                    </div>
                </div>
            </div>
            <div style="display:flex;gap:.5rem;flex-wrap:wrap">
                <?php foreach ($r['services'] as $svc => $status): ?>
                <span class="badge <?= $status === 'active' ? 'badge-green' : 'badge-red' ?>" style="font-size:.68rem"><?= h($svc) ?>: <?= h($status) ?></span>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
<?php endforeach; ?>
</div>

<div class="card">
    <div class="card-header">Service Health Matrix</div>
    <table>
        <tr><th>Server</th><th>nginx</th><th>BIND9</th><th>fail2ban</th><th>Load</th><th>RAM</th><th>Disk</th></tr>
        <?php foreach ($results as $r): ?>
        <tr>
            <td><strong><?= h($r['name']) ?></strong></td>
            <?php foreach (['nginx','named','fail2ban'] as $svc): ?>
            <td><span class="badge <?= ($r['services'][$svc] ?? '') === 'active' ? 'badge-green' : 'badge-red' ?>"><?= h($r['services'][$svc] ?? '?') ?></span></td>
            <?php endforeach; ?>
            <td><?= h($r['load']) ?></td>
            <td><?= $r['ram_pct'] ?>%</td>
            <td><?= $r['disk_pct'] ?>%</td>
        </tr>
        <?php endforeach; ?>
    </table>
</div>

</main>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

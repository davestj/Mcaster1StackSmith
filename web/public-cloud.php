<?php
// public-cloud.php — Public Cloud Kubernetes management.
//
// Mirrors the Home Lab pattern in kubernetes.php but lists clusters where
// environment='public_cloud' and surfaces per-cluster Traefik route data +
// link cards to Grafana / Prometheus / Alertmanager / Traefik dashboard.
//
// Active cluster ?cid=N still routes back to kubernetes.php?cid=N for the
// detail tabs (Overview/Nodes/Workloads/etc) — the K8s API surface is
// environment-agnostic so we don't duplicate that view.

$page_id    = 'public-cloud';
$page_title = 'Public Cloud';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

$clusters = db_rows("
    SELECT *
    FROM   k8s_clusters
    WHERE  environment = 'public_cloud'
    ORDER  BY region, name
");
?>

<div class="page-header">
    <?php if (ss_is_public_cloud()): ?>
        <h1>Kubernetes Clusters</h1>
        <p><?= count($clusters) ?> public-cloud cluster(s) — fronted by Traefik on each libvirt host</p>
    <?php else: ?>
        <h1>Public Cloud Kubernetes</h1>
        <p><?= count($clusters) ?> public-cloud cluster(s) — fronted by Traefik on each libvirt host</p>
    <?php endif; ?>
</div>

<?php if (!$clusters): ?>
<div class="card" style="padding:1rem">
    <p style="color:var(--text-secondary)">No public-cloud clusters registered yet. Run migration <code>016_k8s_cluster_environment.sql</code> to seed <code>mc1k8s-east-cloud</code> and <code>mc1k8s-west-cloud</code>.</p>
</div>
<?php else: ?>

<div class="grid-2">
<?php foreach ($clusters as $c):
    $links = $c['service_links'] ? json_decode($c['service_links'], true) : [];
    $links = is_array($links) ? $links : [];
?>
<div class="card" <?= $c['is_active'] ? 'style="border-color:var(--dnas-green)"' : '' ?>>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem">
        <h3>
            <?= h($c['name']) ?>
            <?php if (!empty($c['region'])): ?>
                <span class="badge badge-gray" style="font-size:.7rem;margin-left:.4rem"><?= h($c['region']) ?></span>
            <?php endif; ?>
        </h3>
        <span class="badge <?= $c['is_active']?'badge-green':'badge-red' ?>"><?= $c['is_active']?'Active':'Inactive' ?></span>
    </div>

    <table style="font-size:.82rem;width:100%">
        <tr><td style="color:var(--text-secondary);width:110px">API</td><td><code><?= h($c['api_server_url']??'—') ?></code></td></tr>
        <tr><td style="color:var(--text-secondary)">Libvirt host</td><td><?= h($c['libvirt_host']??'—') ?></td></tr>
        <tr><td style="color:var(--text-secondary)">Status</td><td id="cs-<?= $c['id'] ?>"><?php
            $st = $c['last_status'] ?? '';
            if      ($st === 'ok')           echo '<span class="badge badge-green">OK</span>';
            elseif  ($st === 'unreachable')  echo '<span class="badge badge-red">Unreachable</span>';
            elseif  ($st === 'auth_failed')  echo '<span class="badge badge-red">Auth failed</span>';
            elseif  ($st === 'timeout')      echo '<span class="badge badge-amber">Timeout</span>';
            elseif  ($st)                    echo '<span class="badge badge-amber">'.h($st).'</span>';
            else                             echo '<span style="color:var(--text-light)">unknown</span>';
        ?></td></tr>
        <tr><td style="color:var(--text-secondary)">Last probe</td><td id="cp-<?= $c['id'] ?>" style="font-size:.78rem">
            <?= $c['last_health_at']
                ? h($c['last_health_at'])
                : ($c['last_ping'] ? h($c['last_ping']) : '<span style="color:var(--text-light)">never</span>')
            ?>
        </td></tr>
        <?php if (!empty($c['server_version'])): ?>
            <tr><td style="color:var(--text-secondary)">Version</td><td style="font-size:.78rem"><code><?= h($c['server_version']) ?></code></td></tr>
        <?php endif; ?>
        <?php if ($c['nodes_total'] !== null): ?>
            <tr><td style="color:var(--text-secondary)">Nodes</td><td><?= (int)$c['nodes_ready'] ?>/<?= (int)$c['nodes_total'] ?> Ready</td></tr>
        <?php endif; ?>
    </table>

    <?php if ($links): ?>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:.4rem;margin-top:.8rem">
        <?php
        // Render in a fixed order so cards line up across regions
        $ordered = [
            ['key'=>'grafana',      'label'=>'Grafana',           'tint'=>'rgba(245,158,11,.10)', 'fg'=>'#f59e0b'],
            ['key'=>'prometheus',   'label'=>'Prometheus',        'tint'=>'rgba(239,68,68,.10)',  'fg'=>'#ef4444'],
            ['key'=>'alertmanager', 'label'=>'Alertmanager',      'tint'=>'rgba(99,102,241,.10)', 'fg'=>'#6366f1'],
            ['key'=>'traefik',      'label'=>'Traefik Dashboard', 'tint'=>'rgba(34,197,94,.10)',  'fg'=>'#22c55e'],
        ];
        foreach ($ordered as $row):
            if (empty($links[$row['key']])) continue;
        ?>
        <a href="<?= h($links[$row['key']]) ?>" target="_blank" rel="noopener" class="mc1-mega-link" style="padding:.5rem .6rem;background:<?= $row['tint'] ?>;border-radius:6px;text-decoration:none;display:flex;align-items:center;gap:.4rem">
            <span style="font-size:.8rem;font-weight:600;color:<?= $row['fg'] ?>"><?= h($row['label']) ?></span>
            <span style="margin-left:auto;font-size:.7rem;color:var(--text-secondary)">↗</span>
        </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!empty($links['apex'])): ?>
        <div style="margin-top:.5rem;font-size:.75rem;color:var(--text-secondary)">
            Apex: <a href="<?= h($links['apex']) ?>" target="_blank" rel="noopener"><code><?= h($links['apex']) ?></code></a>
        </div>
    <?php endif; ?>

    <div style="display:flex;gap:.3rem;margin-top:.8rem;flex-wrap:wrap">
        <?php if ($c['is_active']): ?>
            <a href="/kubernetes.php?cid=<?= $c['id'] ?>" class="btn btn-primary btn-sm" style="flex:1;text-align:center">Manage</a>
        <?php endif; ?>
        <button class="btn btn-ghost btn-sm" onclick="testCluster(<?= $c['id'] ?>, this)">Test</button>
        <button class="btn btn-ghost btn-sm" onclick="loadRoutes(<?= $c['id'] ?>)">Traefik routes</button>
        <button class="btn btn-ghost btn-sm" onclick="issueAgent(<?= $c['id'] ?>)">Issue agent install</button>
    </div>

    <div id="agi-<?= $c['id'] ?>" style="display:none;margin-top:.8rem;border-top:1px solid var(--border-light);padding-top:.5rem">
        <div style="font-size:.78rem;color:var(--text-secondary);margin-bottom:.3rem">Agent install bundle (one-shot bootstrap, expires 24h):</div>
        <textarea id="agi-yaml-<?= $c['id'] ?>" rows="14" style="width:100%;font-family:var(--mono);font-size:.72rem;padding:.4rem;border:1px solid var(--border-light);border-radius:4px;resize:vertical" readonly placeholder="Click 'Issue agent install' to generate..."></textarea>
        <div style="font-size:.72rem;color:var(--text-secondary);margin-top:.3rem">
            On the cluster: <code>kubectl apply -f -</code> &lt;&lt;&lt; this YAML, OR pipe via SSH.
        </div>
    </div>

    <div id="rt-<?= $c['id'] ?>" style="display:none;margin-top:.8rem;border-top:1px solid var(--border-light);padding-top:.5rem">
        <div style="font-size:.75rem;color:var(--text-secondary);margin-bottom:.4rem">Live Traefik routes (<?= h($c['traefik_api_url']??'—') ?>)</div>
        <div id="rt-body-<?= $c['id'] ?>" style="font-size:.78rem">Loading...</div>
    </div>
</div>
<?php endforeach; ?>
</div>

<script>
async function testCluster(id, btn){
    const orig = btn.textContent;
    btn.disabled = true; btn.textContent = 'Testing...';
    try {
        const res = await fetch('/api/k8s/v1/?api=test-cluster', {
            method: 'POST',
            headers: {'Content-Type':'application/json'},
            body: JSON.stringify({id: id})
        }).then(r => r.json());
        const cs = document.getElementById('cs-'+id);
        const cp = document.getElementById('cp-'+id);
        if (res.ok) {
            if (cs) cs.innerHTML = '<span class="badge badge-green">OK</span>';
            if (cp) cp.textContent = res.last_health_at + ' (' + res.rtt_ms + 'ms)';
        } else {
            const lbl = res.status === 'unreachable' ? 'Unreachable'
                      : res.status === 'auth_failed' ? 'Auth failed'
                      : res.status === 'timeout'     ? 'Timeout'
                      : (res.status || 'Error');
            const cls = res.status === 'timeout' ? 'badge-amber' : 'badge-red';
            if (cs) cs.innerHTML = '<span class="badge '+cls+'">'+lbl+'</span>';
            if (cp) cp.textContent = (res.last_health_at||'') + ' (' + (res.rtt_ms||'?') + 'ms)';
        }
        btn.textContent = res.ok ? 'OK' : 'Failed';
        setTimeout(()=>{ btn.textContent = orig; btn.disabled = false; }, 1500);
    } catch (e) {
        btn.textContent = 'Error';
        setTimeout(()=>{ btn.textContent = orig; btn.disabled = false; }, 1500);
    }
}

async function issueAgent(id){
    const panel = document.getElementById('agi-'+id);
    const ta    = document.getElementById('agi-yaml-'+id);
    panel.style.display = 'block';
    ta.value = 'Issuing token...';
    try {
        // 1) issue the per-cluster bootstrap token
        const t = await fetch('/api/k8s-agent/v1/?api=issue_bootstrap', {
            method: 'POST',
            headers: {'Content-Type':'application/json'},
            credentials: 'same-origin',
            body: JSON.stringify({cluster_id: id, expires_hours: 24, note: 'public-cloud.php UI'})
        }).then(r => r.json());
        if (!t.ok) { ta.value = 'Failed to issue token: ' + (t.error || '?'); return; }

        // 2) render the install YAML with the token + cluster_id baked in
        const r = await fetch('/api/k8s-agent/v1/?api=render_install&cluster_id='+id+'&token='+encodeURIComponent(t.token), {
            credentials: 'same-origin'
        }).then(r => r.json());
        if (!r.ok) { ta.value = 'Token issued but render failed: ' + (r.error || '?'); return; }

        ta.value = '# stacksmith-k8-agent install bundle for ' + r.cluster + '\n'
                 + '# Token expires in ' + t.expires_in_h + 'h. Single-use.\n'
                 + r.yaml;
    } catch (e) {
        ta.value = 'Fetch failed: ' + e.message;
    }
}

async function loadRoutes(id){
    const panel = document.getElementById('rt-'+id);
    const body  = document.getElementById('rt-body-'+id);
    panel.style.display = panel.style.display === 'none' ? 'block' : 'none';
    if (panel.style.display === 'none') return;
    body.textContent = 'Loading...';
    try {
        const res = await fetch('/api/k8s/v1/?api=traefik-routes&cid=' + id, {credentials:'same-origin'}).then(r => r.json());
        if (!res || !res.ok) {
            body.innerHTML = '<span style="color:var(--red)">Error: ' + (res && res.error || 'unreachable') + '</span>';
            return;
        }
        const rows = (res.routers || []).filter(r => r.entryPoints && r.entryPoints.indexOf('web') !== -1);
        if (!rows.length) { body.innerHTML = '<span style="color:var(--text-secondary)">no web-entrypoint routers</span>'; return; }
        let html = '<table style="font-size:.75rem;width:100%"><tr><th>Router</th><th>Rule</th><th>Service</th><th>Status</th></tr>';
        rows.forEach(r => {
            const status = r.status === 'enabled' ? '<span class="badge badge-green">enabled</span>' : '<span class="badge badge-red">'+(r.status||'?')+'</span>';
            html += '<tr><td><strong>' + (r.name||'') + '</strong></td><td><code>' + (r.rule||'').replace(/</g,'&lt;') + '</code></td><td>' + (r.service||'') + '</td><td>' + status + '</td></tr>';
        });
        body.innerHTML = html + '</table>';
    } catch (e) {
        body.innerHTML = '<span style="color:var(--red)">Fetch failed: ' + e.message + '</span>';
    }
}
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

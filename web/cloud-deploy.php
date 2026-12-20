<?php
$page_id = 'cloud-deploy'; $page_title = 'Deployments';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

// Ansible playbook inventory
$playbooks = [
    ['site' => 'mcaster1.com', 'dir' => '01_mcaster1.com', 'alias' => 'mediacast1-one', 'has_release' => true],
    ['site' => 'mediacast.one', 'dir' => '01_mediacast.one', 'alias' => 'mediacast1-one', 'has_release' => false],
    ['site' => 'mediacast1.ai', 'dir' => '01_mediacast1.ai', 'alias' => 'mediacast1-one', 'has_release' => false],
    ['site' => 'mediacast.studio', 'dir' => '01_mediacast.studio', 'alias' => 'mediacast1-one', 'has_release' => false],
    ['site' => 'audiorealm.net', 'dir' => '01_audiorealm.com', 'alias' => 'mediacast1-one', 'has_release' => false],
    ['site' => 'casterclub.com', 'dir' => '01_casterclub.com', 'alias' => 'casterclub-com', 'has_release' => false],
    ['site' => 'yp.casterclub.com', 'dir' => '01_yp.casterclub.com', 'alias' => 'yp-casterclub', 'has_release' => false],
    ['site' => 'bthlcorp.com', 'dir' => '00_bthlcorp.com', 'alias' => 'bthlops', 'has_release' => true],
    ['site' => 'bthlradio.com', 'dir' => '00_bthlradio.com', 'alias' => 'bthlradio', 'has_release' => false],
];
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<div class="page-header">
    <h1>Deployments</h1>
    <p>Ansible-managed site deployments &mdash; <?= count($playbooks) ?> sites with playbooks</p>
</div>

<div class="grid-4" style="margin-bottom:1rem">
    <div class="stat-card"><div class="stat-value"><?= count($playbooks) ?></div><div class="stat-label">Ansible Sites</div></div>
    <div class="stat-card"><div class="stat-value"><?= count(array_filter($playbooks, fn($p) => $p['has_release'])) ?></div><div class="stat-label">Release Pipelines</div></div>
    <div class="stat-card"><div class="stat-value">rsync</div><div class="stat-label">Sync Method</div></div>
    <div class="stat-card"><div class="stat-value">SSH</div><div class="stat-label">Transport</div></div>
</div>

<div class="card">
    <div class="card-header">Deployment Playbooks</div>
    <table>
        <tr><th>Site</th><th>Project Dir</th><th>SSH Target</th><th>Release</th><th>Workflow</th></tr>
        <?php foreach ($playbooks as $p): ?>
        <tr>
            <td><strong><a href="https://<?= h($p['site']) ?>" target="_blank" style="text-decoration:none;color:var(--professional-blue)"><?= h($p['site']) ?></a></strong></td>
            <td><code style="font-size:.75rem"><?= h($p['dir']) ?>/ansible/</code></td>
            <td><code><?= h($p['alias']) ?></code></td>
            <td><?= $p['has_release'] ? '<span class="badge badge-green">Yes</span>' : '<span class="badge" style="background:#e2e8f0;color:#64748b">No</span>' ?></td>
            <td style="font-size:.75rem;color:var(--text-secondary)">diff &rarr; pull &rarr; edit &rarr; push</td>
        </tr>
        <?php endforeach; ?>
    </table>
</div>

<div class="grid-2" style="margin-top:1rem">
    <div class="card">
        <div class="card-header">Deployment Commands</div>
        <pre style="padding:.8rem;background:var(--bg-accent);border-radius:8px;font-size:.78rem;line-height:1.8">cd ~/dev/&lt;project&gt;/ansible
ansible-playbook diff.yml          # Compare local vs server
ansible-playbook pull.yml          # Server &rarr; local
ansible-playbook push.yml          # Local &rarr; server
ansible-playbook push.yml --check  # Dry run</pre>
    </div>
    <div class="card">
        <div class="card-header">Architecture</div>
        <div style="padding:1rem;text-align:center">
            <div style="display:inline-flex;align-items:center;gap:1.5rem;font-size:.82rem">
                <div style="padding:.6rem 1rem;background:rgba(59,130,246,.08);border-radius:8px;border:1px solid rgba(59,130,246,.2)">
                    <strong>Local Dev</strong><br><span style="font-size:.72rem;color:var(--text-secondary)">~/dev/</span>
                </div>
                <div style="color:var(--text-secondary)">&xrarr; rsync &xrarr;</div>
                <div style="padding:.6rem 1rem;background:rgba(34,197,94,.08);border-radius:8px;border:1px solid rgba(34,197,94,.2)">
                    <strong>OVH Server</strong><br><span style="font-size:.72rem;color:var(--text-secondary)">/var/www/*/html</span>
                </div>
            </div>
            <p style="font-size:.72rem;color:var(--text-secondary);margin-top:.8rem">Server is source of truth &mdash; always diff then pull before editing locally</p>
        </div>
    </div>
</div>

</main>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

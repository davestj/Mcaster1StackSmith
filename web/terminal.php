<?php
$page_id = 'terminal'; $page_title = 'SSH Terminal';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

// SSH targets from database — GoTTY local terminal first, then all infrastructure hosts
require_once __DIR__ . '/app/inc/infra-hosts.php';
$db_hosts = infraHosts();
$targets = [['name' => 'mc1desktop (local)', 'host' => '127.0.0.1', 'port' => 8022, 'type' => 'gotty']];
foreach ($db_hosts as $h) {
    $targets[] = [
        'name' => $h['name'] . ($h['role'] ? ' — ' . $h['role'] : ''),
        'host' => $h['ip'],
        'user' => $h['ssh_user'] ?: 'dstjohn',
        'port' => $h['ssh_port'] ?: '',
        'type' => 'ssh',
    ];
}
?>
<div class="page-header">
    <h1>SSH Terminal</h1>
    <p>Web-based terminal access to infrastructure hosts. Select a target to connect.</p>
</div>

<div style="display:flex;gap:1rem;margin-bottom:1rem;flex-wrap:wrap;align-items:center">
    <select id="ssh-target" style="padding:.5rem .8rem;background:var(--bg-white);border:1px solid var(--border-medium);border-radius:var(--radius);color:var(--text-primary);font-size:.88rem;min-width:300px">
        <?php foreach ($targets as $i => $t): ?>
        <option value="<?= $i ?>" data-host="<?= h($t['host']) ?>" data-user="<?= h($t['user'] ?? '') ?>" data-port="<?= h($t['port'] ?? '') ?>" data-type="<?= h($t['type'] ?? 'ssh') ?>"><?= h($t['name']) ?> (<?= h($t['host']) ?>)</option>
        <?php endforeach; ?>
    </select>
    <button class="btn btn-primary btn-sm" onclick="connectTerminal()">Connect</button>
    <button class="btn btn-sm" style="background:#7c3aed;color:#fff;border-color:#7c3aed" onclick="openTerminalPopup()">Open in New Window</button>
    <button class="btn btn-ghost btn-sm" onclick="disconnectTerminal()">Disconnect</button>
    <span id="term-status" style="font-size:.82rem;color:var(--text-secondary)">Disconnected</span>
</div>

<div class="card" style="padding:0;overflow:hidden;border-radius:var(--radius-xl)">
    <div style="background:#1e1e2e;padding:.4rem .8rem;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #333">
        <span style="color:#cdd6f4;font-size:.78rem;font-family:var(--mono)" id="term-title">Terminal</span>
        <div style="display:flex;gap:.3rem">
            <span style="width:12px;height:12px;border-radius:50%;background:#f38ba8"></span>
            <span style="width:12px;height:12px;border-radius:50%;background:#fab387"></span>
            <span style="width:12px;height:12px;border-radius:50%;background:#a6e3a1"></span>
        </div>
    </div>
    <iframe id="term-frame" style="width:100%;height:600px;border:none;background:#1e1e2e" src="about:blank"></iframe>
</div>

<div class="grid-3" style="margin-top:1.5rem">
    <div class="card">
        <div class="card-header">Quick Access — Private Lab</div>
        <div style="display:flex;flex-direction:column;gap:.3rem">
            <?php foreach ($targets as $i => $t): if (str_contains($t['host'], '10.')): ?>
            <a href="#" onclick="document.getElementById('ssh-target').value=<?= $i ?>;connectTerminal();return false" style="padding:.3rem .5rem;font-size:.82rem;border-radius:4px;display:flex;justify-content:space-between;align-items:center">
                <span><?= h($t['name']) ?></span>
                <code style="font-size:.72rem;color:var(--text-light)"><?= h($t['host']) ?></code>
            </a>
            <?php endif; endforeach; ?>
        </div>
    </div>
    <div class="card">
        <div class="card-header">Quick Access — Public Cloud</div>
        <div style="display:flex;flex-direction:column;gap:.3rem">
            <?php foreach ($targets as $i => $t): if (!str_contains($t['host'], '10.')): ?>
            <a href="#" onclick="document.getElementById('ssh-target').value=<?= $i ?>;connectTerminal();return false" style="padding:.3rem .5rem;font-size:.82rem;border-radius:4px;display:flex;justify-content:space-between;align-items:center">
                <span><?= h($t['name']) ?></span>
                <code style="font-size:.72rem;color:var(--text-light)"><?= h($t['host']) ?></code>
            </a>
            <?php endif; endforeach; ?>
        </div>
    </div>
    <div class="card">
        <div class="card-header">Teleport Web Access</div>
        <p style="margin-bottom:.8rem">Zero-trust SSH via Teleport — short-lived certificates, session recording, RBAC.</p>
        <a href="https://teleport.bthlcorp.local:3080" target="_blank" class="btn btn-primary btn-sm" style="width:100%;text-align:center">Open Teleport Console</a>
    </div>
</div>

<script>
function getTermUrl(opt) {
    var type = opt.dataset.type;
    var host = opt.dataset.host;
    var port = opt.dataset.port;
    if (type === 'gotty') {
        return 'https://' + (host === '127.0.0.1' ? window.location.hostname : host) + ':' + (port || 8022);
    }
    return 'https://' + window.location.hostname + ':8022';
}

function connectTerminal() {
    var sel = document.getElementById('ssh-target');
    var opt = sel.options[sel.selectedIndex];
    var url = getTermUrl(opt);
    var frame = document.getElementById('term-frame');
    var status = document.getElementById('term-status');
    var title = document.getElementById('term-title');

    frame.src = url;
    if (opt.dataset.type === 'gotty') {
        status.textContent = 'Connected to ' + opt.text;
        title.textContent = opt.text;
    } else {
        var host = opt.dataset.host;
        status.textContent = 'Connected to mc1desktop — SSH to ' + host + ' from the terminal';
        title.textContent = 'mc1desktop → ssh ' + (opt.dataset.user || 'dstjohn') + '@' + host;
    }
    status.style.color = 'var(--dnas-green)';
}

function openTerminalPopup() {
    var sel = document.getElementById('ssh-target');
    var opt = sel.options[sel.selectedIndex];
    var url = getTermUrl(opt);
    var name = opt.text.replace(/[^a-zA-Z0-9]/g, '_');
    var w = window.open(url, 'term_' + name,
        'width=1024,height=700,menubar=no,toolbar=no,location=no,status=no,scrollbars=yes,resizable=yes');
    if (w) w.focus();
}

function disconnectTerminal() {
    document.getElementById('term-frame').src = 'about:blank';
    document.getElementById('term-status').textContent = 'Disconnected';
    document.getElementById('term-status').style.color = 'var(--text-secondary)';
    document.getElementById('term-title').textContent = 'Terminal';
}
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

<?php
$page_id = 'cloud-mail'; $page_title = 'Cloud Mail';

/* ── AJAX handler MUST run before ANY HTML output ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/config.php';
    require_once __DIR__ . '/app/inc/traits.db.class.php';
    require_once __DIR__ . '/app/inc/auth.php';
    $user = ss_current_user();
    if (!$user) { http_response_code(401); echo json_encode(['error' => 'unauthorized']); exit; }
    require_once __DIR__ . '/app/inc/cloud-agent.php';
    header('Content-Type: application/json');
    $action = $_POST['action'];
    $result = null;

    switch ($action) {
        /* ── Service control ── */
        case 'service_action':
            $svc = $_POST['service'] ?? '';
            $cmd = $_POST['cmd'] ?? '';
            if (in_array($svc, ['postfix','dovecot','rspamd']) && in_array($cmd, ['start','stop','restart'])) {
                $result = cloudAgent('us-east', '/mail/service', 'POST', ['service' => $svc, 'action' => $cmd]);
            } else {
                echo json_encode(['error' => 'Invalid service or command']);
                exit;
            }
            break;

        /* ── Domains ── */
        case 'add_domain':
            $domain = trim($_POST['domain'] ?? '');
            if ($domain) {
                $result = cloudAgent('us-east', '/mail/domains', 'POST', ['domain' => $domain]);
            } else {
                echo json_encode(['error' => 'Domain name is required']);
                exit;
            }
            break;

        case 'remove_domain':
            $domain = trim($_POST['domain'] ?? '');
            if ($domain) {
                $result = cloudAgent('us-east', '/mail/domains', 'DELETE', ['domain' => $domain]);
            } else {
                echo json_encode(['error' => 'Domain name is required']);
                exit;
            }
            break;

        /* ── Mailboxes ── */
        case 'create_mailbox':
            $email    = trim($_POST['email'] ?? '');
            $password = $_POST['password'] ?? '';
            if ($email && $password) {
                $result = cloudAgent('us-east', '/mail/mailboxes', 'POST', ['email' => $email, 'password' => $password]);
            } else {
                echo json_encode(['error' => 'Email and password are required']);
                exit;
            }
            break;

        case 'delete_mailbox':
            $email = trim($_POST['email'] ?? '');
            if ($email) {
                $result = cloudAgent('us-east', '/mail/mailboxes', 'DELETE', ['email' => $email]);
            } else {
                echo json_encode(['error' => 'Email is required']);
                exit;
            }
            break;

        case 'reset_password':
            $email    = trim($_POST['email'] ?? '');
            $password = $_POST['password'] ?? '';
            if ($email && $password) {
                $result = cloudAgent('us-east', '/mail/mailboxes/password', 'POST', ['email' => $email, 'password' => $password]);
            } else {
                echo json_encode(['error' => 'Email and new password are required']);
                exit;
            }
            break;

        /* ── Aliases ── */
        case 'add_alias':
            $source = trim($_POST['source'] ?? '');
            $destination = trim($_POST['destination'] ?? '');
            if ($source && $destination) {
                $result = cloudAgent('us-east', '/mail/aliases', 'POST', ['source' => $source, 'destination' => $destination]);
            } else {
                echo json_encode(['error' => 'Source and destination are required']);
                exit;
            }
            break;

        case 'delete_alias':
            $source = trim($_POST['source'] ?? '');
            $destination = trim($_POST['destination'] ?? '');
            if ($source) {
                $result = cloudAgent('us-east', '/mail/aliases', 'DELETE', ['source' => $source, 'destination' => $destination]);
            } else {
                echo json_encode(['error' => 'Alias source is required']);
                exit;
            }
            break;

        /* ── Queue ── */
        case 'flush_queue':
            $result = cloudAgent('us-east', '/mail/queue', 'POST', ['action' => 'flush']);
            break;

        case 'delete_message':
            $id = trim($_POST['id'] ?? '');
            if ($id) {
                $result = cloudAgent('us-east', '/mail/queue', 'DELETE', ['id' => $id]);
            } else {
                echo json_encode(['error' => 'Message ID is required']);
                exit;
            }
            break;

        case 'hold_message':
            $id = trim($_POST['id'] ?? '');
            if ($id) {
                $result = cloudAgent('us-east', '/mail/queue', 'POST', ['action' => 'hold', 'id' => $id]);
            } else {
                echo json_encode(['error' => 'Message ID is required']);
                exit;
            }
            break;

        case 'release_message':
            $id = trim($_POST['id'] ?? '');
            if ($id) {
                $result = cloudAgent('us-east', '/mail/queue', 'POST', ['action' => 'release', 'id' => $id]);
            } else {
                echo json_encode(['error' => 'Message ID is required']);
                exit;
            }
            break;

        /* ── Settings ── */
        case 'update_setting':
            $key   = trim($_POST['key'] ?? '');
            $value = trim($_POST['value'] ?? '');
            $svc   = trim($_POST['service'] ?? 'postfix');
            if ($key && $value) {
                $result = cloudAgent('us-east', '/mail/settings', 'POST', ['service' => $svc, 'key' => $key, 'value' => $value]);
            } else {
                echo json_encode(['error' => 'Key and value are required']);
                exit;
            }
            break;

        case 'restart_service':
            $svc = $_POST['service'] ?? '';
            if (in_array($svc, ['postfix','dovecot','rspamd'])) {
                $result = cloudAgent('us-east', '/mail/service', 'POST', ['service' => $svc, 'action' => 'restart']);
            } else {
                echo json_encode(['error' => 'Invalid service']);
                exit;
            }
            break;

        /* ── DKIM ── */
        case 'regenerate_dkim':
            $domain = trim($_POST['domain'] ?? '');
            if ($domain) {
                $result = cloudAgent('us-east', '/mail/dkim/regenerate', 'POST', ['domain' => $domain]);
            } else {
                echo json_encode(['error' => 'Domain is required']);
                exit;
            }
            break;

        /* ── Logs ── */
        case 'fetch_logs':
            $lines = (int)($_POST['lines'] ?? 20);
            $result = cloudAgent('us-east', '/mail/logs', 'GET');
            break;

        /* ── Refresh data endpoints ── */
        case 'refresh_status':
            $result = cloudAgent('us-east', '/mail/status');
            break;

        case 'refresh_domains':
            $result = cloudAgent('us-east', '/mail/domains');
            break;

        case 'refresh_mailboxes':
            $result = cloudAgent('us-east', '/mail/mailboxes');
            break;

        case 'refresh_aliases':
            $result = cloudAgent('us-east', '/mail/aliases');
            break;

        case 'refresh_queue':
            $result = cloudAgent('us-east', '/mail/queue');
            break;

        case 'refresh_settings':
            $result = cloudAgent('us-east', '/mail/settings');
            break;

        case 'refresh_dkim':
            $result = cloudAgent('us-east', '/mail/dkim');
            break;

        default:
            echo json_encode(['error' => 'Unknown action']);
            exit;
    }

    echo json_encode($result ?: ['error' => 'Agent unreachable or returned no data']);
    exit;
}

/* ── Normal page render ── */
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/cloud-agent.php';

/* ── Load initial data from US-East agent ── */
$mail_status   = cloudAgent('us-east', '/mail/status');
$mail_domains  = cloudAgent('us-east', '/mail/domains');
$mail_boxes    = cloudAgent('us-east', '/mail/mailboxes');
$mail_aliases  = cloudAgent('us-east', '/mail/aliases');
$mail_queue    = cloudAgent('us-east', '/mail/queue');
$mail_settings = cloudAgent('us-east', '/mail/settings');
$mail_dkim     = cloudAgent('us-east', '/mail/dkim');

/* ── Normalize status ── */
$postfix_status = 'unknown'; $dovecot_status = 'unknown'; $rspamd_status = 'unknown';
if ($mail_status) {
    $postfix_status = $mail_status['postfix'] ?? ($mail_status['services']['postfix'] ?? 'unknown');
    $dovecot_status = $mail_status['dovecot'] ?? ($mail_status['services']['dovecot'] ?? 'unknown');
    $rspamd_status  = $mail_status['rspamd']  ?? ($mail_status['services']['rspamd']  ?? 'unknown');
}

$domains = [];
if ($mail_domains) {
    $domains = $mail_domains['domains'] ?? (is_array($mail_domains) && !isset($mail_domains['error']) ? $mail_domains : []);
}

$mailboxes = [];
if ($mail_boxes) {
    $mailboxes = $mail_boxes['mailboxes'] ?? (is_array($mail_boxes) && !isset($mail_boxes['error']) ? $mail_boxes : []);
}

$aliases = [];
if ($mail_aliases) {
    $aliases = $mail_aliases['aliases'] ?? (is_array($mail_aliases) && !isset($mail_aliases['error']) ? $mail_aliases : []);
}

$queue_active   = 0; $queue_deferred = 0; $queue_hold = 0; $queue_total = 0;
$queue_messages = [];
if ($mail_queue) {
    $queue_active   = (int)($mail_queue['active']   ?? 0);
    $queue_deferred = (int)($mail_queue['deferred']  ?? 0);
    $queue_hold     = (int)($mail_queue['hold']      ?? 0);
    $queue_total    = (int)($mail_queue['total']     ?? $mail_queue['size'] ?? 0);
    $queue_messages = $mail_queue['messages'] ?? [];
}

$settings_postfix = [];
$settings_dovecot = [];
if ($mail_settings) {
    $settings_postfix = $mail_settings['postfix'] ?? [];
    $settings_dovecot = $mail_settings['dovecot'] ?? [];
}

$dkim_data = [];
if ($mail_dkim) {
    $dkim_data = $mail_dkim['domains'] ?? (is_array($mail_dkim) && !isset($mail_dkim['error']) ? $mail_dkim : []);
}

$svc_badge = function(string $status): string {
    $class = $status === 'active' ? 'badge-green' : ($status === 'unknown' ? 'badge-yellow' : 'badge-red');
    return '<span class="badge ' . $class . '">' . h($status) . '</span>';
};
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<!-- ===== PAGE HEADER ===== -->
<div class="page-header">
    <h1>Cloud Mail</h1>
    <p>Postfix + Dovecot + Rspamd mail system on US-East (135.148.27.174)</p>
</div>

<!-- ===== TABS ===== -->
<div class="tabs" id="mail-tabs">
    <button class="tab active" data-t="dashboard">Dashboard</button>
    <button class="tab" data-t="domains">Domains</button>
    <button class="tab" data-t="mailboxes">Mailboxes</button>
    <button class="tab" data-t="aliases">Aliases &amp; Forwarding</button>
    <button class="tab" data-t="queue">Queue</button>
    <button class="tab" data-t="settings">Settings</button>
    <button class="tab" data-t="dkim">DKIM / SPF / DMARC</button>
</div>

<!-- ============================================================ -->
<!-- TAB 1 — DASHBOARD                                            -->
<!-- ============================================================ -->
<div class="tab-content active" id="t-dashboard">

    <!-- Service status cards -->
    <div class="grid-4" style="margin-bottom:1.25rem">
        <div class="stat-card">
            <div class="stat-value" style="font-size:1.2rem" id="dash-postfix-badge"><?= $svc_badge($postfix_status) ?></div>
            <div class="stat-label">Postfix (SMTP)</div>
            <div style="margin-top:.5rem;display:flex;gap:.25rem;justify-content:center">
                <button class="ec2-btn ec2-btn-sm" onclick="svcAction('postfix','start')" title="Start">Start</button>
                <button class="ec2-btn ec2-btn-sm" onclick="svcAction('postfix','stop')" title="Stop">Stop</button>
                <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="svcAction('postfix','restart')" title="Restart">Restart</button>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-value" style="font-size:1.2rem" id="dash-dovecot-badge"><?= $svc_badge($dovecot_status) ?></div>
            <div class="stat-label">Dovecot (IMAP)</div>
            <div style="margin-top:.5rem;display:flex;gap:.25rem;justify-content:center">
                <button class="ec2-btn ec2-btn-sm" onclick="svcAction('dovecot','start')">Start</button>
                <button class="ec2-btn ec2-btn-sm" onclick="svcAction('dovecot','stop')">Stop</button>
                <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="svcAction('dovecot','restart')">Restart</button>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-value" style="font-size:1.2rem" id="dash-rspamd-badge"><?= $svc_badge($rspamd_status) ?></div>
            <div class="stat-label">Rspamd (Filter)</div>
            <div style="margin-top:.5rem;display:flex;gap:.25rem;justify-content:center">
                <button class="ec2-btn ec2-btn-sm" onclick="svcAction('rspamd','start')">Start</button>
                <button class="ec2-btn ec2-btn-sm" onclick="svcAction('rspamd','stop')">Stop</button>
                <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="svcAction('rspamd','restart')">Restart</button>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-value" id="dash-queue-total"><?= $queue_total ?></div>
            <div class="stat-label">Queue Total</div>
            <div style="margin-top:.35rem;font-size:.72rem;color:var(--text-secondary)">
                Active: <strong id="dash-q-active"><?= $queue_active ?></strong> |
                Deferred: <strong id="dash-q-deferred"><?= $queue_deferred ?></strong> |
                Hold: <strong id="dash-q-hold"><?= $queue_hold ?></strong>
            </div>
        </div>
    </div>

    <!-- Quick stats row -->
    <div class="grid-3" style="margin-bottom:1.25rem">
        <div class="stat-card">
            <div class="stat-value" id="dash-domain-count"><?= count($domains) ?></div>
            <div class="stat-label">Domains</div>
        </div>
        <div class="stat-card">
            <div class="stat-value" id="dash-mailbox-count"><?= count($mailboxes) ?></div>
            <div class="stat-label">Mailboxes</div>
        </div>
        <div class="stat-card">
            <div class="stat-value" id="dash-alias-count"><?= count($aliases) ?></div>
            <div class="stat-label">Aliases</div>
        </div>
    </div>

    <!-- Recent mail log -->
    <div class="card">
        <div class="card-header">
            <span>Recent Mail Log</span>
            <button class="ec2-btn ec2-btn-sm" onclick="loadMailLogs()">Refresh</button>
        </div>
        <pre id="mail-log-output" style="max-height:400px;overflow-y:auto;padding:.75rem;font-size:.75rem;line-height:1.5;background:var(--bg-accent);border-radius:0 0 var(--radius) var(--radius);margin:0;white-space:pre-wrap;word-break:break-all;color:var(--text-primary)">Loading mail logs...</pre>
    </div>
</div>

<!-- ============================================================ -->
<!-- TAB 2 — DOMAINS                                              -->
<!-- ============================================================ -->
<div class="tab-content" id="t-domains">

    <!-- Add domain form -->
    <div class="card" style="margin-bottom:1.25rem">
        <div class="card-header"><span>Add Mail Domain</span></div>
        <div style="padding:.75rem">
            <form onsubmit="event.preventDefault();addDomain()" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                <div style="flex:1;min-width:250px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem;color:var(--text-secondary)">Domain Name</label>
                    <input type="text" id="add-domain-name" class="ec2-input" placeholder="example.com" required>
                </div>
                <button type="submit" class="ec2-btn ec2-btn-primary">Add Domain</button>
            </form>
        </div>
    </div>

    <!-- Domains table -->
    <div class="card">
        <div class="card-header">
            <span>Mail Domains <span style="font-weight:400;color:var(--text-light);font-size:.8rem" id="domains-count">(<?= count($domains) ?>)</span></span>
            <button class="ec2-btn ec2-btn-sm" onclick="loadDomains()">Refresh</button>
        </div>
        <div class="ec2-grid-container" id="domains-table">
            <?php if (count($domains) > 0): ?>
            <table class="ec2-grid">
                <thead><tr><th>Domain</th><th>Mailboxes</th><th>MX Record</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($domains as $d):
                    $dname   = is_array($d) ? ($d['domain'] ?? $d['name'] ?? '') : $d;
                    $dstatus = is_array($d) ? ($d['status'] ?? 'active') : 'active';
                    $dmx     = is_array($d) ? ($d['mx'] ?? '') : '';
                    $dcount  = 0;
                    foreach ($mailboxes as $mb) {
                        $mbe = is_array($mb) ? ($mb['email'] ?? $mb['address'] ?? '') : $mb;
                        if (strpos($mbe, '@') !== false && explode('@', $mbe)[1] === $dname) $dcount++;
                    }
                ?>
                <tr>
                    <td style="font-weight:600"><?= h($dname) ?></td>
                    <td><?= $dcount ?></td>
                    <td><code style="font-size:.75rem"><?= h($dmx ?: 'mail.' . $dname) ?></code></td>
                    <td><span class="badge <?= $dstatus === 'active' ? 'badge-green' : 'badge-yellow' ?>"><?= h($dstatus) ?></span></td>
                    <td>
                        <button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="removeDomain('<?= h($dname) ?>')">Remove</button>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
                <div class="ec2-empty"><p>No domain data available. Agent may be unreachable.</p></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- TAB 3 — MAILBOXES                                            -->
<!-- ============================================================ -->
<div class="tab-content" id="t-mailboxes">

    <div class="card" style="margin-bottom:1.25rem">
        <div class="card-header">
            <span>Mailboxes <span style="font-weight:400;color:var(--text-light);font-size:.8rem" id="mailboxes-count">(<?= count($mailboxes) ?>)</span></span>
            <div style="display:flex;gap:.35rem">
                <button class="ec2-btn ec2-btn-sm" onclick="loadMailboxes()">Refresh</button>
                <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="openModal('modal-create-mailbox')">Create Mailbox</button>
            </div>
        </div>
        <div class="ec2-grid-container" id="mailboxes-table">
            <?php if (count($mailboxes) > 0): ?>
            <table class="ec2-grid">
                <thead><tr><th>Email</th><th>Domain</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($mailboxes as $mb):
                    $mb_email  = is_array($mb) ? ($mb['email'] ?? $mb['address'] ?? '') : $mb;
                    $mb_domain = is_array($mb) ? ($mb['domain'] ?? '') : '';
                    if (!$mb_domain && strpos($mb_email, '@') !== false) $mb_domain = explode('@', $mb_email)[1];
                    $mb_status = is_array($mb) ? ($mb['status'] ?? 'active') : 'active';
                ?>
                <tr>
                    <td style="font-weight:600"><?= h($mb_email) ?></td>
                    <td><code style="font-size:.75rem"><?= h($mb_domain) ?></code></td>
                    <td><span class="badge <?= $mb_status === 'active' ? 'badge-green' : 'badge-red' ?>"><?= h($mb_status) ?></span></td>
                    <td style="white-space:nowrap">
                        <button class="ec2-btn ec2-btn-sm" onclick="openResetPassword('<?= h($mb_email) ?>')">Reset Password</button>
                        <button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteMailbox('<?= h($mb_email) ?>')">Delete</button>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
                <div class="ec2-empty"><p>No mailboxes found. Agent may be unreachable or no mailboxes configured.</p></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- TAB 4 — ALIASES & FORWARDING                                 -->
<!-- ============================================================ -->
<div class="tab-content" id="t-aliases">

    <!-- Add alias form -->
    <div class="card" style="margin-bottom:1.25rem">
        <div class="card-header"><span>Add Virtual Alias</span></div>
        <div style="padding:.75rem">
            <form onsubmit="event.preventDefault();addAlias()" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                <div style="flex:1;min-width:200px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem;color:var(--text-secondary)">Source Email</label>
                    <input type="email" id="alias-source" class="ec2-input" placeholder="alias@domain.com" required>
                </div>
                <div style="flex:0 0 auto;display:flex;align-items:center;padding-bottom:.1rem;font-size:1.1rem;color:var(--text-secondary);font-weight:700">&rarr;</div>
                <div style="flex:1;min-width:200px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem;color:var(--text-secondary)">Destination Email</label>
                    <input type="email" id="alias-destination" class="ec2-input" placeholder="user@domain.com" required>
                </div>
                <button type="submit" class="ec2-btn ec2-btn-primary">Add Alias</button>
            </form>
        </div>
    </div>

    <!-- Aliases table -->
    <div class="card">
        <div class="card-header">
            <span>Virtual Aliases <span style="font-weight:400;color:var(--text-light);font-size:.8rem" id="aliases-count">(<?= count($aliases) ?>)</span></span>
            <button class="ec2-btn ec2-btn-sm" onclick="loadAliases()">Refresh</button>
        </div>
        <div class="ec2-grid-container" id="aliases-table">
            <?php if (count($aliases) > 0): ?>
            <table class="ec2-grid">
                <thead><tr><th>Source</th><th></th><th>Destination</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($aliases as $a):
                    $a_source = is_array($a) ? ($a['source'] ?? $a['from'] ?? '') : $a;
                    $a_dest   = is_array($a) ? ($a['destination'] ?? $a['to'] ?? '') : '';
                ?>
                <tr>
                    <td style="font-weight:600"><code style="font-size:.8rem"><?= h($a_source) ?></code></td>
                    <td style="color:var(--text-secondary);font-weight:700;text-align:center">&rarr;</td>
                    <td><code style="font-size:.8rem"><?= h($a_dest) ?></code></td>
                    <td>
                        <button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteAlias('<?= h($a_source) ?>','<?= h($a_dest) ?>')">Delete</button>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
                <div class="ec2-empty"><p>No aliases configured.</p></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- TAB 5 — QUEUE                                                -->
<!-- ============================================================ -->
<div class="tab-content" id="t-queue">

    <!-- Queue summary -->
    <div class="grid-4" style="margin-bottom:1.25rem">
        <div class="stat-card">
            <div class="stat-value" id="q-total"><?= $queue_total ?></div>
            <div class="stat-label">Total</div>
        </div>
        <div class="stat-card">
            <div class="stat-value" id="q-active"><?= $queue_active ?></div>
            <div class="stat-label">Active</div>
        </div>
        <div class="stat-card">
            <div class="stat-value" id="q-deferred"><?= $queue_deferred ?></div>
            <div class="stat-label">Deferred</div>
        </div>
        <div class="stat-card">
            <div class="stat-value" id="q-hold"><?= $queue_hold ?></div>
            <div class="stat-label">Hold</div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <span>Mail Queue</span>
            <div style="display:flex;gap:.35rem">
                <button class="ec2-btn ec2-btn-sm" onclick="loadQueue()">Refresh</button>
                <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="flushQueue()">Flush All</button>
            </div>
        </div>
        <div class="ec2-grid-container" id="queue-table">
            <?php if (count($queue_messages) > 0): ?>
            <table class="ec2-grid">
                <thead><tr><th>ID</th><th>Sender</th><th>Recipients</th><th>Size</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($queue_messages as $msg):
                    $mid     = is_array($msg) ? ($msg['id'] ?? '') : '';
                    $sender  = is_array($msg) ? ($msg['sender'] ?? $msg['from'] ?? '') : '';
                    $recip   = is_array($msg) ? ($msg['recipients'] ?? $msg['to'] ?? '') : '';
                    if (is_array($recip)) $recip = implode(', ', $recip);
                    $size    = is_array($msg) ? ($msg['size'] ?? '') : '';
                    $mstatus = is_array($msg) ? ($msg['status'] ?? 'queued') : 'queued';
                    $status_class = $mstatus === 'active' ? 'badge-green' : ($mstatus === 'deferred' ? 'badge-yellow' : ($mstatus === 'hold' ? 'badge-red' : 'badge-gray'));
                ?>
                <tr>
                    <td><code style="font-size:.72rem"><?= h($mid) ?></code></td>
                    <td style="font-size:.82rem"><?= h($sender) ?></td>
                    <td style="font-size:.82rem;max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= h($recip) ?></td>
                    <td style="font-size:.82rem"><?= h($size) ?></td>
                    <td><span class="badge <?= $status_class ?>"><?= h($mstatus) ?></span></td>
                    <td style="white-space:nowrap">
                        <button class="ec2-btn ec2-btn-sm" onclick="releaseMessage('<?= h($mid) ?>')" title="Release">Release</button>
                        <button class="ec2-btn ec2-btn-sm" onclick="holdMessage('<?= h($mid) ?>')" title="Hold">Hold</button>
                        <button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteMessage('<?= h($mid) ?>')" title="Delete">Delete</button>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
                <div class="ec2-empty"><p>Mail queue is empty.</p></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- TAB 6 — SETTINGS                                             -->
<!-- ============================================================ -->
<div class="tab-content" id="t-settings">

    <div class="grid-2" style="margin-bottom:1.25rem">

        <!-- Postfix settings -->
        <div class="card">
            <div class="card-header">
                <span>Postfix Configuration</span>
                <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="svcAction('postfix','restart')">Restart Postfix</button>
            </div>
            <div id="settings-postfix-table">
                <table class="data-table">
                <?php
                $pf_keys = ['myhostname','mydomain','myorigin','mydestination','message_size_limit','smtpd_tls_security_level','smtp_tls_security_level','smtpd_sasl_auth_enable','inet_interfaces','inet_protocols'];
                foreach ($pf_keys as $k):
                    $v = $settings_postfix[$k] ?? '--';
                ?>
                <tr>
                    <td style="width:220px;font-weight:600;font-size:.82rem;color:var(--text-secondary)"><?= h($k) ?></td>
                    <td style="font-size:.82rem;font-family:var(--mono)" id="pf-<?= h($k) ?>"><?= h($v) ?></td>
                    <td style="width:60px;text-align:right">
                        <button class="ec2-btn ec2-btn-sm" onclick="openEditSetting('postfix','<?= h($k) ?>','<?= h(addslashes($v)) ?>')">Edit</button>
                    </td>
                </tr>
                <?php endforeach; ?>
                </table>
            </div>
        </div>

        <!-- Dovecot settings -->
        <div class="card">
            <div class="card-header">
                <span>Dovecot Configuration</span>
                <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="svcAction('dovecot','restart')">Restart Dovecot</button>
            </div>
            <div id="settings-dovecot-table">
                <table class="data-table">
                <?php
                $dc_keys = ['protocols','ssl','ssl_cert','ssl_key','mail_location','auth_mechanisms','disable_plaintext_auth','login_greeting'];
                foreach ($dc_keys as $k):
                    $v = $settings_dovecot[$k] ?? '--';
                ?>
                <tr>
                    <td style="width:220px;font-weight:600;font-size:.82rem;color:var(--text-secondary)"><?= h($k) ?></td>
                    <td style="font-size:.82rem;font-family:var(--mono)" id="dc-<?= h($k) ?>"><?= h($v) ?></td>
                    <td style="width:60px;text-align:right">
                        <button class="ec2-btn ec2-btn-sm" onclick="openEditSetting('dovecot','<?= h($k) ?>','<?= h(addslashes($v)) ?>')">Edit</button>
                    </td>
                </tr>
                <?php endforeach; ?>
                </table>
            </div>
        </div>
    </div>

    <!-- Rspamd -->
    <div class="card">
        <div class="card-header">
            <span>Rspamd</span>
            <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="svcAction('rspamd','restart')">Restart Rspamd</button>
        </div>
        <div style="padding:.75rem;font-size:.85rem;color:var(--text-secondary)">
            Rspamd configuration is managed via its web UI and configuration files on the server. Use the service controls on the Dashboard tab to manage the Rspamd service.
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- TAB 7 — DKIM / SPF / DMARC                                  -->
<!-- ============================================================ -->
<div class="tab-content" id="t-dkim">

    <div id="dkim-cards">
    <?php foreach ($domains as $d):
        $dname = is_array($d) ? ($d['domain'] ?? $d['name'] ?? '') : $d;
        $dk = null;
        foreach ($dkim_data as $dd) {
            $dn = is_array($dd) ? ($dd['domain'] ?? '') : '';
            if ($dn === $dname) { $dk = $dd; break; }
        }
        $dkim_key  = is_array($dk) ? ($dk['public_key'] ?? $dk['key'] ?? '') : '';
        $dkim_sel  = is_array($dk) ? ($dk['selector'] ?? 'mail') : 'mail';
        $spf_rec   = is_array($dk) ? ($dk['spf'] ?? '') : '';
        $dmarc_rec = is_array($dk) ? ($dk['dmarc'] ?? '') : '';
    ?>
    <div class="card" style="margin-bottom:1.25rem">
        <div class="card-header">
            <span style="font-weight:700"><?= h($dname) ?></span>
            <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="regenerateDkim('<?= h($dname) ?>')">Regenerate DKIM Key</button>
        </div>
        <div style="padding:.75rem">
            <div style="margin-bottom:1rem">
                <div style="font-size:.78rem;font-weight:700;margin-bottom:.3rem;color:var(--text-secondary)">DKIM Public Key <span class="badge badge-blue" style="font-size:.65rem">selector: <?= h($dkim_sel) ?></span></div>
                <pre style="padding:.5rem;background:var(--bg-accent);border-radius:var(--radius);font-size:.72rem;line-height:1.5;white-space:pre-wrap;word-break:break-all;margin:0;border:1px solid var(--border-light)" id="dkim-key-<?= h($dname) ?>"><?= h($dkim_key ?: 'No DKIM key found. Click "Regenerate DKIM Key" to create one.') ?></pre>
            </div>
            <div class="grid-2" style="gap:.75rem">
                <div>
                    <div style="font-size:.78rem;font-weight:700;margin-bottom:.3rem;color:var(--text-secondary)">SPF Record</div>
                    <div style="padding:.5rem;background:var(--bg-accent);border-radius:var(--radius);font-size:.78rem;font-family:var(--mono);border:1px solid var(--border-light)" id="spf-<?= h($dname) ?>"><?= h($spf_rec ?: 'v=spf1 mx a ~all') ?></div>
                </div>
                <div>
                    <div style="font-size:.78rem;font-weight:700;margin-bottom:.3rem;color:var(--text-secondary)">DMARC Record</div>
                    <div style="padding:.5rem;background:var(--bg-accent);border-radius:var(--radius);font-size:.78rem;font-family:var(--mono);border:1px solid var(--border-light)" id="dmarc-<?= h($dname) ?>"><?= h($dmarc_rec ?: 'v=DMARC1; p=quarantine; rua=mailto:postmaster@' . $dname) ?></div>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>

    <?php if (count($domains) === 0): ?>
    <div class="card">
        <div class="ec2-empty"><p>No domains configured. Add domains in the Domains tab first.</p></div>
    </div>
    <?php endif; ?>
    </div>
</div>

<!-- ============================================================ -->
<!-- MODALS                                                       -->
<!-- ============================================================ -->

<!-- Create Mailbox Modal -->
<div class="ss-modal" id="modal-create-mailbox" style="display:none" onclick="if(event.target===this)closeModal('modal-create-mailbox')">
    <div class="ss-modal-content" style="max-width:480px">
        <div class="ss-modal-header">
            <h2>Create Mailbox</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-create-mailbox')">&times;</button>
        </div>
        <form onsubmit="event.preventDefault();createMailbox()">
            <div class="ec2-form-row">
                <label>Email Address</label>
                <input type="email" id="cm-email" class="ec2-input" placeholder="user@domain.com" required>
            </div>
            <div class="ec2-form-row">
                <label>Password</label>
                <input type="password" id="cm-password" class="ec2-input" placeholder="Strong password" required minlength="8">
            </div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Create Mailbox</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-create-mailbox')">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- Reset Password Modal -->
<div class="ss-modal" id="modal-reset-password" style="display:none" onclick="if(event.target===this)closeModal('modal-reset-password')">
    <div class="ss-modal-content" style="max-width:480px">
        <div class="ss-modal-header">
            <h2>Reset Password</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-reset-password')">&times;</button>
        </div>
        <form onsubmit="event.preventDefault();submitResetPassword()">
            <div class="ec2-form-row">
                <label>Mailbox</label>
                <input type="text" id="rp-email" class="ec2-input" readonly style="background:var(--bg-accent);color:var(--text-secondary)">
            </div>
            <div class="ec2-form-row">
                <label>New Password</label>
                <input type="password" id="rp-password" class="ec2-input" placeholder="New password" required minlength="8">
            </div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Reset Password</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-reset-password')">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Setting Modal -->
<div class="ss-modal" id="modal-edit-setting" style="display:none" onclick="if(event.target===this)closeModal('modal-edit-setting')">
    <div class="ss-modal-content" style="max-width:520px">
        <div class="ss-modal-header">
            <h2>Edit Setting</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-edit-setting')">&times;</button>
        </div>
        <form onsubmit="event.preventDefault();submitEditSetting()">
            <input type="hidden" id="es-service">
            <input type="hidden" id="es-key">
            <div class="ec2-form-row">
                <label>Service</label>
                <input type="text" id="es-service-display" class="ec2-input" readonly style="background:var(--bg-accent);color:var(--text-secondary)">
            </div>
            <div class="ec2-form-row">
                <label>Setting</label>
                <input type="text" id="es-key-display" class="ec2-input" readonly style="background:var(--bg-accent);color:var(--text-secondary)">
            </div>
            <div class="ec2-form-row">
                <label>Value</label>
                <input type="text" id="es-value" class="ec2-input" required>
            </div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Save</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-edit-setting')">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================ -->
<!-- SCRIPTS                                                      -->
<!-- ============================================================ -->
<script src="/app/js/vms-core.js"></script>
<script>
/* ── API Helper ── */
function mailApi(action, body) {
    var params = 'action=' + encodeURIComponent(action);
    if (body) params += '&' + new URLSearchParams(body).toString();
    return fetch('cloud-mail.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        credentials: 'same-origin',
        body: params
    }).then(function(r) { return r.json(); }).catch(function() { return {error: 'Network error'}; });
}

/* ── Tab Switching ── */
var currentTab = 'dashboard';

document.querySelectorAll('#mail-tabs .tab').forEach(function(t) {
    t.addEventListener('click', function() {
        document.querySelectorAll('#mail-tabs .tab').forEach(function(x) { x.classList.remove('active'); });
        document.querySelectorAll('.tab-content').forEach(function(x) { x.classList.remove('active'); });
        t.classList.add('active');
        currentTab = t.dataset.t;
        document.getElementById('t-' + currentTab).classList.add('active');
        onTabSwitch(currentTab);
    });
});

function onTabSwitch(tab) {
    if (tab === 'dashboard') loadMailLogs();
    if (tab === 'queue') loadQueue();
}

/* ── Service Actions ── */
function svcAction(service, cmd) {
    if (cmd === 'stop' && !confirm('Stop ' + service + '? This will interrupt mail service.')) return;
    ssToast('Sending ' + cmd + ' to ' + service + '...', 'info');
    mailApi('service_action', {service: service, cmd: cmd}).then(function(d) {
        if (d && !d.error) {
            ssToast(service + ' ' + cmd + ' successful', 'success');
            refreshStatus();
        } else {
            ssToast(d.error || 'Failed to ' + cmd + ' ' + service, 'error');
        }
    });
}

function refreshStatus() {
    mailApi('refresh_status').then(function(d) {
        if (!d || d.error) return;
        var ps = d.postfix || (d.services ? d.services.postfix : 'unknown') || 'unknown';
        var ds = d.dovecot || (d.services ? d.services.dovecot : 'unknown') || 'unknown';
        var rs = d.rspamd  || (d.services ? d.services.rspamd  : 'unknown') || 'unknown';
        updateBadge('dash-postfix-badge', ps);
        updateBadge('dash-dovecot-badge', ds);
        updateBadge('dash-rspamd-badge', rs);
    });
}

function updateBadge(id, status) {
    var cls = status === 'active' ? 'badge-green' : (status === 'unknown' ? 'badge-yellow' : 'badge-red');
    var el = document.getElementById(id);
    if (el) el.innerHTML = '<span class="badge ' + cls + '">' + esc(status) + '</span>';
}

/* ── Dashboard: Mail Logs ── */
function loadMailLogs() {
    var el = document.getElementById('mail-log-output');
    el.textContent = 'Loading mail logs...';
    mailApi('fetch_logs', {lines: 20}).then(function(d) {
        if (d && d.lines) {
            el.textContent = (Array.isArray(d.lines) ? d.lines.join('\n') : d.lines);
        } else if (d && d.log) {
            el.textContent = d.log;
        } else if (d && d.output) {
            el.textContent = d.output;
        } else if (d && d.error) {
            el.textContent = 'Error: ' + d.error;
        } else {
            el.textContent = 'No log data available.';
        }
    });
}

/* ── Domains ── */
function loadDomains() {
    mailApi('refresh_domains').then(function(d) {
        if (!d || d.error) { ssToast(d ? d.error : 'Failed to load domains', 'error'); return; }
        var domains = d.domains || [];
        var el = document.getElementById('domains-table');
        document.getElementById('domains-count').textContent = '(' + domains.length + ')';
        document.getElementById('dash-domain-count').textContent = domains.length;
        if (domains.length === 0) {
            el.innerHTML = '<div class="ec2-empty"><p>No domains configured.</p></div>';
            return;
        }
        var html = '<table class="ec2-grid"><thead><tr><th>Domain</th><th>Mailboxes</th><th>MX Record</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
        domains.forEach(function(dd) {
            var name = (typeof dd === 'object') ? (dd.domain || dd.name || '') : dd;
            var st = (typeof dd === 'object') ? (dd.status || 'active') : 'active';
            var mx = (typeof dd === 'object') ? (dd.mx || '') : '';
            var cnt = (typeof dd === 'object') ? (dd.mailbox_count || '0') : '0';
            var stcls = st === 'active' ? 'badge-green' : 'badge-yellow';
            html += '<tr><td style="font-weight:600">' + esc(name) + '</td><td>' + esc(cnt) + '</td>';
            html += '<td><code style="font-size:.75rem">' + esc(mx || 'mail.' + name) + '</code></td>';
            html += '<td><span class="badge ' + stcls + '">' + esc(st) + '</span></td>';
            html += '<td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="removeDomain(\'' + esc(name) + '\')">Remove</button></td></tr>';
        });
        html += '</tbody></table>';
        el.innerHTML = html;
    });
}

function addDomain() {
    var name = document.getElementById('add-domain-name').value.trim();
    if (!name) return;
    ssToast('Adding domain ' + name + '...', 'info');
    mailApi('add_domain', {domain: name}).then(function(d) {
        if (d && !d.error) {
            ssToast('Domain added: ' + name, 'success');
            document.getElementById('add-domain-name').value = '';
            loadDomains();
        } else {
            ssToast(d.error || 'Failed to add domain', 'error');
        }
    });
}

function removeDomain(domain) {
    if (!confirm('Remove domain "' + domain + '"? All mailboxes and aliases for this domain will be affected. This cannot be undone.')) return;
    ssToast('Removing domain ' + domain + '...', 'info');
    mailApi('remove_domain', {domain: domain}).then(function(d) {
        if (d && !d.error) {
            ssToast('Domain removed: ' + domain, 'success');
            loadDomains();
        } else {
            ssToast(d.error || 'Failed to remove domain', 'error');
        }
    });
}

/* ── Mailboxes ── */
function loadMailboxes() {
    mailApi('refresh_mailboxes').then(function(d) {
        if (!d || d.error) { ssToast(d ? d.error : 'Failed to load mailboxes', 'error'); return; }
        var mbs = d.mailboxes || [];
        var el = document.getElementById('mailboxes-table');
        document.getElementById('mailboxes-count').textContent = '(' + mbs.length + ')';
        document.getElementById('dash-mailbox-count').textContent = mbs.length;
        if (mbs.length === 0) {
            el.innerHTML = '<div class="ec2-empty"><p>No mailboxes found.</p></div>';
            return;
        }
        var html = '<table class="ec2-grid"><thead><tr><th>Email</th><th>Domain</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
        mbs.forEach(function(mb) {
            var email = (typeof mb === 'object') ? (mb.email || mb.address || '') : mb;
            var domain = (typeof mb === 'object') ? (mb.domain || '') : '';
            if (!domain && email.indexOf('@') > -1) domain = email.split('@')[1];
            var st = (typeof mb === 'object') ? (mb.status || 'active') : 'active';
            var stcls = st === 'active' ? 'badge-green' : 'badge-red';
            html += '<tr><td style="font-weight:600">' + esc(email) + '</td>';
            html += '<td><code style="font-size:.75rem">' + esc(domain) + '</code></td>';
            html += '<td><span class="badge ' + stcls + '">' + esc(st) + '</span></td>';
            html += '<td style="white-space:nowrap"><button class="ec2-btn ec2-btn-sm" onclick="openResetPassword(\'' + esc(email) + '\')">Reset Password</button> ';
            html += '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteMailbox(\'' + esc(email) + '\')">Delete</button></td></tr>';
        });
        html += '</tbody></table>';
        el.innerHTML = html;
    });
}

function createMailbox() {
    var email = document.getElementById('cm-email').value.trim();
    var pass  = document.getElementById('cm-password').value;
    if (!email || !pass) return;
    ssToast('Creating mailbox ' + email + '...', 'info');
    mailApi('create_mailbox', {email: email, password: pass}).then(function(d) {
        if (d && !d.error) {
            ssToast('Mailbox created: ' + email, 'success');
            closeModal('modal-create-mailbox');
            document.getElementById('cm-email').value = '';
            document.getElementById('cm-password').value = '';
            loadMailboxes();
        } else {
            ssToast(d.error || 'Failed to create mailbox', 'error');
        }
    });
}

function deleteMailbox(email) {
    if (!confirm('Delete mailbox "' + email + '"? All mail data will be lost. This cannot be undone.')) return;
    ssToast('Deleting mailbox ' + email + '...', 'info');
    mailApi('delete_mailbox', {email: email}).then(function(d) {
        if (d && !d.error) {
            ssToast('Mailbox deleted: ' + email, 'success');
            loadMailboxes();
        } else {
            ssToast(d.error || 'Failed to delete mailbox', 'error');
        }
    });
}

function openResetPassword(email) {
    document.getElementById('rp-email').value = email;
    document.getElementById('rp-password').value = '';
    openModal('modal-reset-password');
}

function submitResetPassword() {
    var email = document.getElementById('rp-email').value;
    var pass  = document.getElementById('rp-password').value;
    if (!pass) return;
    ssToast('Resetting password for ' + email + '...', 'info');
    mailApi('reset_password', {email: email, password: pass}).then(function(d) {
        if (d && !d.error) {
            ssToast('Password reset for ' + email, 'success');
            closeModal('modal-reset-password');
        } else {
            ssToast(d.error || 'Failed to reset password', 'error');
        }
    });
}

/* ── Aliases ── */
function loadAliases() {
    mailApi('refresh_aliases').then(function(d) {
        if (!d || d.error) { ssToast(d ? d.error : 'Failed to load aliases', 'error'); return; }
        var als = d.aliases || [];
        var el = document.getElementById('aliases-table');
        document.getElementById('aliases-count').textContent = '(' + als.length + ')';
        document.getElementById('dash-alias-count').textContent = als.length;
        if (als.length === 0) {
            el.innerHTML = '<div class="ec2-empty"><p>No aliases configured.</p></div>';
            return;
        }
        var html = '<table class="ec2-grid"><thead><tr><th>Source</th><th></th><th>Destination</th><th>Actions</th></tr></thead><tbody>';
        als.forEach(function(a) {
            var src = (typeof a === 'object') ? (a.source || a.from || '') : a;
            var dst = (typeof a === 'object') ? (a.destination || a.to || '') : '';
            html += '<tr><td style="font-weight:600"><code style="font-size:.8rem">' + esc(src) + '</code></td>';
            html += '<td style="color:var(--text-secondary);font-weight:700;text-align:center">&rarr;</td>';
            html += '<td><code style="font-size:.8rem">' + esc(dst) + '</code></td>';
            html += '<td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteAlias(\'' + esc(src) + '\',\'' + esc(dst) + '\')">Delete</button></td></tr>';
        });
        html += '</tbody></table>';
        el.innerHTML = html;
    });
}

function addAlias() {
    var src = document.getElementById('alias-source').value.trim();
    var dst = document.getElementById('alias-destination').value.trim();
    if (!src || !dst) return;
    ssToast('Adding alias ' + src + ' -> ' + dst + '...', 'info');
    mailApi('add_alias', {source: src, destination: dst}).then(function(d) {
        if (d && !d.error) {
            ssToast('Alias added: ' + src + ' -> ' + dst, 'success');
            document.getElementById('alias-source').value = '';
            document.getElementById('alias-destination').value = '';
            loadAliases();
        } else {
            ssToast(d.error || 'Failed to add alias', 'error');
        }
    });
}

function deleteAlias(src, dst) {
    if (!confirm('Delete alias "' + src + '" -> "' + dst + '"?')) return;
    mailApi('delete_alias', {source: src, destination: dst}).then(function(d) {
        if (d && !d.error) {
            ssToast('Alias deleted', 'success');
            loadAliases();
        } else {
            ssToast(d.error || 'Failed to delete alias', 'error');
        }
    });
}

/* ── Queue ── */
function loadQueue() {
    mailApi('refresh_queue').then(function(d) {
        if (!d || d.error) { ssToast(d ? d.error : 'Failed to load queue', 'error'); return; }
        var total = d.total || d.size || 0;
        var active = d.active || 0;
        var deferred = d.deferred || 0;
        var hold = d.hold || 0;
        document.getElementById('q-total').textContent = total;
        document.getElementById('q-active').textContent = active;
        document.getElementById('q-deferred').textContent = deferred;
        document.getElementById('q-hold').textContent = hold;
        document.getElementById('dash-queue-total').textContent = total;
        document.getElementById('dash-q-active').textContent = active;
        document.getElementById('dash-q-deferred').textContent = deferred;
        document.getElementById('dash-q-hold').textContent = hold;

        var msgs = d.messages || [];
        var el = document.getElementById('queue-table');
        if (msgs.length === 0) {
            el.innerHTML = '<div class="ec2-empty"><p>Mail queue is empty.</p></div>';
            return;
        }
        var html = '<table class="ec2-grid"><thead><tr><th>ID</th><th>Sender</th><th>Recipients</th><th>Size</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
        msgs.forEach(function(msg) {
            var id = (typeof msg === 'object') ? (msg.id || '') : '';
            var sender = (typeof msg === 'object') ? (msg.sender || msg.from || '') : '';
            var recip = (typeof msg === 'object') ? (msg.recipients || msg.to || '') : '';
            if (Array.isArray(recip)) recip = recip.join(', ');
            var sz = (typeof msg === 'object') ? (msg.size || '') : '';
            var st = (typeof msg === 'object') ? (msg.status || 'queued') : 'queued';
            var stcls = st === 'active' ? 'badge-green' : (st === 'deferred' ? 'badge-yellow' : (st === 'hold' ? 'badge-red' : 'badge-gray'));
            html += '<tr><td><code style="font-size:.72rem">' + esc(id) + '</code></td>';
            html += '<td style="font-size:.82rem">' + esc(sender) + '</td>';
            html += '<td style="font-size:.82rem;max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + esc(recip) + '</td>';
            html += '<td style="font-size:.82rem">' + esc(sz) + '</td>';
            html += '<td><span class="badge ' + stcls + '">' + esc(st) + '</span></td>';
            html += '<td style="white-space:nowrap">';
            html += '<button class="ec2-btn ec2-btn-sm" onclick="releaseMessage(\'' + esc(id) + '\')">Release</button> ';
            html += '<button class="ec2-btn ec2-btn-sm" onclick="holdMessage(\'' + esc(id) + '\')">Hold</button> ';
            html += '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteMessage(\'' + esc(id) + '\')">Delete</button>';
            html += '</td></tr>';
        });
        html += '</tbody></table>';
        el.innerHTML = html;
    });
}

function flushQueue() {
    if (!confirm('Flush the entire mail queue? This will attempt to deliver all queued messages immediately.')) return;
    ssToast('Flushing mail queue...', 'info');
    mailApi('flush_queue').then(function(d) {
        if (d && !d.error) {
            ssToast('Mail queue flushed', 'success');
            loadQueue();
        } else {
            ssToast(d.error || 'Failed to flush queue', 'error');
        }
    });
}

function deleteMessage(id) {
    if (!confirm('Delete message ' + id + ' from the queue? This cannot be undone.')) return;
    mailApi('delete_message', {id: id}).then(function(d) {
        if (d && !d.error) {
            ssToast('Message deleted', 'success');
            loadQueue();
        } else {
            ssToast(d.error || 'Failed to delete message', 'error');
        }
    });
}

function holdMessage(id) {
    mailApi('hold_message', {id: id}).then(function(d) {
        if (d && !d.error) {
            ssToast('Message placed on hold', 'success');
            loadQueue();
        } else {
            ssToast(d.error || 'Failed to hold message', 'error');
        }
    });
}

function releaseMessage(id) {
    mailApi('release_message', {id: id}).then(function(d) {
        if (d && !d.error) {
            ssToast('Message released', 'success');
            loadQueue();
        } else {
            ssToast(d.error || 'Failed to release message', 'error');
        }
    });
}

/* ── Settings ── */
function openEditSetting(service, key, value) {
    document.getElementById('es-service').value = service;
    document.getElementById('es-key').value = key;
    document.getElementById('es-service-display').value = service;
    document.getElementById('es-key-display').value = key;
    document.getElementById('es-value').value = value === '--' ? '' : value;
    openModal('modal-edit-setting');
}

function submitEditSetting() {
    var svc = document.getElementById('es-service').value;
    var key = document.getElementById('es-key').value;
    var val = document.getElementById('es-value').value.trim();
    if (!val) { ssToast('Value cannot be empty', 'warn'); return; }
    ssToast('Updating ' + svc + ' setting: ' + key + '...', 'info');
    mailApi('update_setting', {service: svc, key: key, value: val}).then(function(d) {
        if (d && !d.error) {
            ssToast('Setting updated. Restart ' + svc + ' to apply.', 'success');
            closeModal('modal-edit-setting');
            // Update the display value
            var prefix = svc === 'postfix' ? 'pf-' : 'dc-';
            var cell = document.getElementById(prefix + key);
            if (cell) cell.textContent = val;
        } else {
            ssToast(d.error || 'Failed to update setting', 'error');
        }
    });
}

/* ── DKIM ── */
function regenerateDkim(domain) {
    if (!confirm('Regenerate DKIM key for "' + domain + '"? You will need to update your DNS TXT record after regeneration.')) return;
    ssToast('Regenerating DKIM key for ' + domain + '...', 'info');
    mailApi('regenerate_dkim', {domain: domain}).then(function(d) {
        if (d && !d.error) {
            ssToast('DKIM key regenerated for ' + domain + '. Update your DNS records.', 'success');
            var keyEl = document.getElementById('dkim-key-' + domain);
            if (keyEl && (d.public_key || d.key)) {
                keyEl.textContent = d.public_key || d.key;
            }
        } else {
            ssToast(d.error || 'Failed to regenerate DKIM key', 'error');
        }
    });
}

/* ── Init ── */
window.addEventListener('load', function() {
    loadMailLogs();
});
</script>
<style>
.tab-content { display:none; }
.tab-content.active { display:block; }
.data-table { width:100%; border-collapse:collapse; }
.data-table td { padding:.55rem .75rem; border-bottom:1px solid var(--border-light); }
.data-table tr:last-child td { border-bottom:none; }
.grid-3 { display:grid; grid-template-columns:repeat(3,1fr); gap:.75rem; }
</style>
</main>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

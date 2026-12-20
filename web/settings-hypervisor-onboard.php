<?php
$page_id = 'settings'; $page_title = 'Onboard Hypervisor';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

/* ── Inline agent proxy ── */
if (isset($_GET['proxy'])) {
    header('Content-Type: application/json');
    $ip     = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $_GET['ip'] ?? '');
    $port   = intval($_GET['port'] ?? 9590);
    $token  = $_GET['token'] ?? '';
    $path   = '/' . ltrim(preg_replace('/[^a-zA-Z0-9\/\-_]/', '', $_GET['path'] ?? 'health'), '/');
    $scheme = ($_GET['scheme'] ?? 'https') === 'http' ? 'http' : 'https';

    if (!$ip) { echo json_encode(['error' => 'IP address required']); exit; }
    if ($port < 1 || $port > 65535) { echo json_encode(['error' => 'Invalid port']); exit; }

    $url = $scheme . '://' . $ip . ':' . $port . $path;
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER     => $token ? ["Authorization: Bearer $token"] : [],
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err) {
        echo json_encode(['error' => $err, 'status' => 0]);
    } else {
        $decoded = json_decode($body, true);
        echo json_encode(['status' => $code, 'data' => $decoded ?: $body]);
    }
    exit;
}

/* ── Inline register handler ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['register'])) {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) { echo json_encode(['error' => 'Invalid JSON']); exit; }

    require_once __DIR__ . '/app/inc/db.php';
    $db = ss_db();
    if (!$db) { echo json_encode(['error' => 'Database unavailable']); exit; }

    $name      = $input['name'] ?? '';
    $host      = $input['host'] ?? '';
    $port      = intval($input['port'] ?? 9590);
    $token     = $input['token'] ?? '';
    $scheme    = $input['scheme'] ?? 'https';
    $dns       = $input['dns'] ?? '';
    $hv_type   = $input['hypervisor_type'] ?? 'kvm';
    $os        = $input['os'] ?? '';
    $cpu_model = $input['cpu_model'] ?? '';
    $cores     = intval($input['cores'] ?? 0);
    $ram_gb    = intval($input['ram_gb'] ?? 0);
    $disk_gb   = intval($input['disk_gb'] ?? 0);
    $rg_id     = $input['resource_group_id'] ?? null;
    $rg_new    = $input['resource_group_new'] ?? '';
    $poll_int  = intval($input['poll_interval'] ?? 60);
    $features  = $input['features'] ?? '';
    $roles     = $input['roles'] ?? '';

    if (!$name || !$host) { echo json_encode(['error' => 'Name and host are required']); exit; }

    // Insert into kvm_hosts
    $stmt = $db->prepare("INSERT INTO kvm_hosts (name, host, port, token, platform, dns, os, cpu_model, cores, ram_gb, disk_gb, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'online', NOW())");
    $stmt->bind_param('ssisssssiis', $name, $host, $port, $token, $hv_type, $dns, $os, $cpu_model, $cores, $ram_gb, $disk_gb);
    if (!$stmt->execute()) {
        echo json_encode(['error' => 'Insert failed: ' . $stmt->error]);
        exit;
    }
    $host_id = $stmt->insert_id;

    // Resource group
    $final_rg_id = null;
    if ($rg_new) {
        $rgStmt = $db->prepare("INSERT INTO resource_groups (name, description, color, created_at) VALUES (?, ?, '#3b82f6', NOW())");
        $rgDesc = 'Auto-created during hypervisor onboarding';
        $rgStmt->bind_param('ss', $rg_new, $rgDesc);
        if ($rgStmt->execute()) $final_rg_id = $rgStmt->insert_id;
    } elseif ($rg_id) {
        $final_rg_id = intval($rg_id);
    }

    if ($final_rg_id) {
        $memStmt = $db->prepare("INSERT INTO resource_group_members (resource_group_id, resource_type, resource_id, resource_name, added_at) VALUES (?, 'host', ?, ?, NOW())");
        $memStmt->bind_param('iss', $final_rg_id, $name, $name);
        $memStmt->execute();
    }

    // Agent config
    if ($poll_int || $features || $roles) {
        $cfgItems = [];
        if ($poll_int) $cfgItems['poll_interval'] = $poll_int;
        if ($features) $cfgItems['features'] = $features;
        if ($roles) $cfgItems['roles'] = $roles;
        foreach ($cfgItems as $k => $v) {
            $cfgStmt = $db->prepare("INSERT INTO agent_configs (target, target_type, config_key, config_value, updated_at) VALUES (?, 'host', ?, ?, NOW())");
            $vStr = strval($v);
            $cfgStmt->bind_param('sss', $name, $k, $vStr);
            $cfgStmt->execute();
        }
    }

    echo json_encode(['ok' => true, 'host_id' => $host_id, 'resource_group_id' => $final_rg_id]);
    exit;
}
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<style>
/* ── Wizard Step Indicator (same as kubernetes-wizard.php) ── */
.wiz-steps {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0;
    padding: 1.5rem 2rem 2rem;
    margin: -1.5rem -2rem 1.5rem;
    background: var(--bg-white);
    border-bottom: 1px solid var(--border-light);
    box-shadow: var(--shadow-soft);
    position: relative;
}
.wiz-step-item {
    display: flex; align-items: center; gap: 0; cursor: pointer; position: relative;
}
.wiz-step-item:not(:last-child) { margin-right: 0; }
.wiz-step-node {
    display: flex; flex-direction: column; align-items: center; gap: .45rem;
    min-width: 100px; position: relative; z-index: 2;
}
.wiz-step-circle {
    width: 44px; height: 44px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    font-size: .95rem; font-weight: 700;
    border: 3px solid var(--border-medium); background: var(--bg-white); color: var(--text-light);
    transition: all .3s ease; position: relative;
}
.wiz-step-circle svg { width: 20px; height: 20px; }
.wiz-step-label {
    font-size: .72rem; font-weight: 600; color: var(--text-light);
    text-transform: uppercase; letter-spacing: .06em;
    transition: color .3s ease; text-align: center; white-space: nowrap;
}
.wiz-step-line {
    width: 80px; height: 3px; background: var(--border-light);
    border-radius: 2px; transition: background .3s ease;
    margin: 0 .25rem; margin-bottom: 1.2rem;
}
.wiz-step-item.active .wiz-step-circle {
    border-color: var(--mcaster-blue);
    background: linear-gradient(135deg, var(--mcaster-blue), var(--mcaster-cyan));
    color: #fff;
    box-shadow: 0 0 0 4px rgba(14, 165, 233, .15), 0 4px 12px rgba(14, 165, 233, .25);
}
.wiz-step-item.active .wiz-step-label { color: var(--mcaster-blue); }
.wiz-step-item.completed .wiz-step-circle {
    border-color: var(--dnas-green);
    background: linear-gradient(135deg, var(--dnas-green), var(--dnas-accent));
    color: #fff;
    box-shadow: 0 2px 8px rgba(34, 197, 94, .2);
}
.wiz-step-item.completed .wiz-step-label { color: var(--dnas-accent); }
.wiz-step-item.completed + .wiz-step-line,
.wiz-step-line.completed { background: var(--dnas-green); }

/* ── Wizard Content ── */
.wiz-panel { display: none; animation: wizFadeIn .35s ease; }
.wiz-panel.active { display: block; }
@keyframes wizFadeIn {
    from { opacity: 0; transform: translateY(8px); }
    to   { opacity: 1; transform: translateY(0); }
}

.wiz-card {
    background: var(--bg-white); border: 1px solid var(--border-light);
    border-radius: var(--radius-xl); padding: 2rem; box-shadow: var(--shadow-soft);
    max-width: 880px; margin: 0 auto;
}
.wiz-card-header {
    display: flex; align-items: center; gap: .75rem;
    margin-bottom: 1.75rem; padding-bottom: 1rem;
    border-bottom: 1px solid var(--border-light);
}
.wiz-card-header svg { width: 36px; height: 36px; flex-shrink: 0; }
.wiz-card-header h2 { font-size: 1.15rem; font-weight: 700; color: var(--text-primary); margin: 0; }
.wiz-card-header p { font-size: .82rem; color: var(--text-secondary); margin: .15rem 0 0; }

/* ── Form elements ── */
.wiz-field { margin-bottom: 1.25rem; }
.wiz-field label {
    display: block; font-size: .82rem; font-weight: 600;
    color: var(--text-primary); margin-bottom: .35rem;
}
.wiz-field .wiz-hint { font-size: .72rem; color: var(--text-light); margin-top: .2rem; }
.wiz-input {
    width: 100%; padding: .55rem .85rem; font-size: .88rem; font-family: var(--font);
    border: 1.5px solid var(--border-medium); border-radius: var(--radius);
    background: var(--bg-white); color: var(--text-primary);
    transition: border-color .2s, box-shadow .2s; box-sizing: border-box;
}
.wiz-input:focus {
    outline: none; border-color: var(--mcaster-blue);
    box-shadow: 0 0 0 3px rgba(14, 165, 233, .1);
}
.wiz-input::placeholder { color: var(--text-light); }
select.wiz-input { cursor: pointer; }

.wiz-row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 1.25rem; }
.wiz-row-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 1.25rem; }
.wiz-row-4 { display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 1rem; }

/* ── Navigation buttons ── */
.wiz-nav {
    display: flex; justify-content: space-between; align-items: center;
    margin-top: 2rem; padding-top: 1.25rem; border-top: 1px solid var(--border-light);
}
.wiz-btn {
    display: inline-flex; align-items: center; gap: .5rem;
    padding: .65rem 1.5rem; font-size: .88rem; font-weight: 600; font-family: var(--font);
    border: none; border-radius: var(--radius); cursor: pointer; transition: all .2s ease;
}
.wiz-btn:hover { transform: translateY(-1px); box-shadow: var(--shadow-medium); }
.wiz-btn-back {
    background: var(--bg-accent); color: var(--text-secondary); border: 1px solid var(--border-medium);
}
.wiz-btn-back:hover { color: var(--text-primary); border-color: var(--text-secondary); }
.wiz-btn-next {
    background: linear-gradient(135deg, var(--mcaster-blue), var(--mcaster-cyan)); color: #fff;
}
.wiz-btn-next:hover { box-shadow: 0 4px 14px rgba(14, 165, 233, .35); }
.wiz-btn-deploy {
    background: linear-gradient(135deg, var(--dnas-green), var(--dnas-accent)); color: #fff;
    padding: .75rem 2rem; font-size: .95rem;
}
.wiz-btn-deploy:hover { box-shadow: 0 4px 14px rgba(34, 197, 94, .35); }
.wiz-btn:disabled { opacity: .45; cursor: not-allowed; transform: none; box-shadow: none; }

/* ── Connection status ── */
.conn-status {
    display: flex; align-items: center; gap: .6rem;
    padding: .85rem 1.2rem; border-radius: var(--radius-lg);
    margin-top: 1rem; font-size: .88rem; font-weight: 600;
    transition: all .3s ease;
}
.conn-status.idle { background: var(--bg-accent); color: var(--text-light); }
.conn-status.testing {
    background: rgba(14, 165, 233, .06); color: var(--mcaster-blue);
    border: 1px solid rgba(14, 165, 233, .15);
}
.conn-status.ok {
    background: rgba(34, 197, 94, .06); color: var(--dnas-green);
    border: 1px solid rgba(34, 197, 94, .2);
}
.conn-status.fail {
    background: rgba(239, 68, 68, .06); color: var(--red);
    border: 1px solid rgba(239, 68, 68, .2);
}

/* ── Profile cards grid ── */
.profile-grid {
    display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
    gap: 1rem; margin-top: 1rem;
}
.profile-card {
    background: var(--bg-white); border: 1px solid var(--border-light);
    border-radius: var(--radius-lg); padding: 1.15rem 1.25rem;
    transition: box-shadow .15s;
}
.profile-card:hover { box-shadow: var(--shadow-medium); }
.profile-card-header {
    display: flex; align-items: center; gap: .6rem;
    margin-bottom: .85rem; padding-bottom: .65rem;
    border-bottom: 1px solid var(--border-light);
}
.profile-card-header svg { width: 24px; height: 24px; flex-shrink: 0; }
.profile-card-header h3 {
    font-size: .88rem; font-weight: 700; color: var(--text-primary); margin: 0;
}
.profile-card-row {
    display: flex; justify-content: space-between; align-items: center;
    padding: .3rem 0; font-size: .82rem;
}
.profile-card-row .label { color: var(--text-light); font-weight: 600; }
.profile-card-row .value { color: var(--text-primary); font-weight: 500; font-family: var(--mono); font-size: .78rem; }

/* ── Disk type badges ── */
.disk-badge {
    display: inline-flex; align-items: center; padding: 2px 8px;
    border-radius: 10px; font-size: .68rem; font-weight: 700; letter-spacing: .03em;
}
.disk-badge-nvme { background: rgba(139, 92, 246, .1); color: #7c3aed; }
.disk-badge-ssd  { background: rgba(59, 130, 246, .1); color: #2563eb; }
.disk-badge-hdd  { background: rgba(107, 114, 128, .1); color: #6b7280; }

/* ── Service status dots ── */
.svc-dot {
    display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: .4rem;
}
.svc-dot-active   { background: #22c55e; box-shadow: 0 0 4px rgba(34, 197, 94, .4); }
.svc-dot-inactive { background: #ef4444; box-shadow: 0 0 4px rgba(239, 68, 68, .3); }

/* ── Hypervisor type badges ── */
.hv-type-badge {
    display: inline-flex; align-items: center; gap: .35rem; padding: 3px 10px;
    border-radius: 10px; font-size: .72rem; font-weight: 700;
}
.hv-type-kvm    { background: rgba(59, 130, 246, .1); color: #2563eb; }
.hv-type-hyperv { background: rgba(245, 158, 11, .1); color: #d97706; }
.hv-type-proxmox { background: rgba(34, 197, 94, .1); color: #16a34a; }
.hv-type-vbox   { background: rgba(34, 197, 94, .1); color: #16a34a; }
.hv-type-none   { background: rgba(107, 114, 128, .1); color: #6b7280; }

/* ── Checkbox group ── */
.wiz-check-group { display: flex; flex-direction: column; gap: .75rem; margin-top: .5rem; }
.wiz-check {
    display: flex; align-items: flex-start; gap: .65rem; padding: .75rem 1rem;
    border: 1.5px solid var(--border-light); border-radius: var(--radius);
    cursor: pointer; transition: all .15s; background: var(--bg-white);
}
.wiz-check:hover { border-color: var(--mcaster-blue); background: rgba(14, 165, 233, .02); }
.wiz-check input[type="checkbox"] {
    margin-top: .15rem; accent-color: var(--mcaster-blue); width: 16px; height: 16px; flex-shrink: 0;
}
.wiz-check-text { flex: 1; }
.wiz-check-title { font-weight: 600; font-size: .85rem; color: var(--text-primary); }
.wiz-check-desc { font-size: .72rem; color: var(--text-secondary); margin-top: .1rem; }

/* ── Tag input ── */
.tag-container {
    display: flex; flex-wrap: wrap; gap: .4rem; padding: .4rem .6rem;
    border: 1.5px solid var(--border-medium); border-radius: var(--radius);
    background: var(--bg-white); min-height: 40px; cursor: text;
    transition: border-color .2s;
}
.tag-container:focus-within { border-color: var(--mcaster-blue); box-shadow: 0 0 0 3px rgba(14, 165, 233, .1); }
.tag-pill {
    display: inline-flex; align-items: center; gap: .3rem; padding: .2rem .6rem;
    background: rgba(14, 165, 233, .08); border: 1px solid rgba(14, 165, 233, .2);
    border-radius: 6px; font-size: .78rem; font-weight: 600; color: var(--mcaster-blue);
}
.tag-pill .tag-x {
    cursor: pointer; font-size: .85rem; line-height: 1; opacity: .6;
    transition: opacity .15s;
}
.tag-pill .tag-x:hover { opacity: 1; }
.tag-input {
    border: none; outline: none; background: transparent; font-size: .82rem;
    font-family: var(--font); color: var(--text-primary); min-width: 100px; flex: 1;
}

/* ── Review table ── */
.wiz-review-table { width: 100%; border-collapse: collapse; }
.wiz-review-table th {
    text-align: left; padding: .5rem .75rem; font-size: .68rem; font-weight: 700;
    text-transform: uppercase; letter-spacing: .06em; color: var(--text-light);
    background: var(--bg-accent); border-bottom: 2px solid var(--border-light);
}
.wiz-review-table td {
    padding: .55rem .75rem; font-size: .85rem;
    border-bottom: 1px solid var(--border-light); color: var(--text-primary);
}
.wiz-review-table td:first-child {
    font-weight: 600; color: var(--text-secondary); width: 200px;
}
.wiz-review-section {
    font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .08em;
    color: var(--mcaster-blue); padding: .8rem .75rem .4rem; background: var(--bg-white);
    border-bottom: 1px solid var(--border-light);
}

/* ── Responsive ── */
@media (max-width: 768px) {
    .wiz-steps { flex-wrap: wrap; gap: .5rem; padding: 1rem; }
    .wiz-step-line { display: none; }
    .wiz-card { padding: 1.25rem; }
    .wiz-row-2, .wiz-row-3, .wiz-row-4 { grid-template-columns: 1fr; }
    .profile-grid { grid-template-columns: 1fr; }
    .wiz-nav { flex-wrap: wrap; gap: .5rem; }
}

@keyframes spin { to { transform: rotate(360deg); } }
</style>

<!-- ── Wizard Step Indicators ── -->
<div class="wiz-steps" id="wiz-steps">
    <div class="wiz-step-item active" data-step="1" onclick="wizGoTo(1)">
        <div class="wiz-step-node">
            <div class="wiz-step-circle">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="5" r="3"/><circle cx="5" cy="19" r="3"/><circle cx="19" cy="19" r="3"/><line x1="12" y1="8" x2="5" y2="16"/><line x1="12" y1="8" x2="19" y2="16"/></svg>
            </div>
            <span class="wiz-step-label">Connect</span>
        </div>
    </div>
    <div class="wiz-step-line" id="wiz-line-1"></div>
    <div class="wiz-step-item" data-step="2" onclick="wizGoTo(2)">
        <div class="wiz-step-node">
            <div class="wiz-step-circle">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="7" rx="2"/><rect x="2" y="14" width="20" height="7" rx="2"/><circle cx="6" cy="6.5" r="1" fill="currentColor"/><circle cx="6" cy="17.5" r="1" fill="currentColor"/></svg>
            </div>
            <span class="wiz-step-label">Profile</span>
        </div>
    </div>
    <div class="wiz-step-line" id="wiz-line-2"></div>
    <div class="wiz-step-item" data-step="3" onclick="wizGoTo(3)">
        <div class="wiz-step-node">
            <div class="wiz-step-circle">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="6" y="6" width="12" height="12" rx="2"/><line x1="9" y1="4" x2="9" y2="6"/><line x1="15" y1="4" x2="15" y2="6"/><line x1="9" y1="18" x2="9" y2="20"/><line x1="15" y1="18" x2="15" y2="20"/><line x1="4" y1="9" x2="6" y2="9"/><line x1="4" y1="15" x2="6" y2="15"/><line x1="18" y1="9" x2="20" y2="9"/><line x1="18" y1="15" x2="20" y2="15"/></svg>
            </div>
            <span class="wiz-step-label">Configure</span>
        </div>
    </div>
    <div class="wiz-step-line" id="wiz-line-3"></div>
    <div class="wiz-step-item" data-step="4" onclick="wizGoTo(4)">
        <div class="wiz-step-node">
            <div class="wiz-step-circle">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2L3 7.5v9L12 22l9-5.5v-9L12 2z"/><path d="M10 9l6 3-6 3V9z" fill="currentColor"/></svg>
            </div>
            <span class="wiz-step-label">Register</span>
        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════════
     STEP 1 — Connect to Agent
     ══════════════════════════════════════════════════════════════════ -->
<div class="wiz-panel active" id="wiz-panel-1">
<div class="wiz-card">
    <div class="wiz-card-header">
        <svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="5" r="3.5" fill="url(#gOb1)"/><circle cx="5" cy="19" r="3.5" fill="url(#gOb1)" opacity=".7"/><circle cx="19" cy="19" r="3.5" fill="url(#gOb1)" opacity=".7"/><line x1="12" y1="8.5" x2="5" y2="15.5" stroke="#3b82f6" stroke-width="2"/><line x1="12" y1="8.5" x2="19" y2="15.5" stroke="#3b82f6" stroke-width="2"/><defs><linearGradient id="gOb1" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs></svg>
        <div>
            <h2>Connect to Agent</h2>
            <p>Enter the connection details for the StackSmith agent running on the target hypervisor.</p>
        </div>
    </div>

    <div class="wiz-row-2">
        <div class="wiz-field">
            <label for="ob-ip">IP Address or Hostname <span style="color:var(--red)">*</span></label>
            <input type="text" id="ob-ip" class="wiz-input" placeholder="192.168.1.50 or kvm-3.local">
            <div class="wiz-hint">The address where the StackSmith agent is listening.</div>
        </div>
        <div class="wiz-field">
            <label for="ob-port">Agent Port</label>
            <input type="number" id="ob-port" class="wiz-input" value="9590" min="1" max="65535">
            <div class="wiz-hint">Default: 9590</div>
        </div>
    </div>

    <div class="wiz-row-2">
        <div class="wiz-field">
            <label for="ob-token">Agent Token</label>
            <input type="text" id="ob-token" class="wiz-input" placeholder="Auto-filled from server, or paste custom token">
            <div class="wiz-hint">Bearer token for agent authentication. Leave blank for unauthenticated agents.</div>
        </div>
        <div class="wiz-field">
            <label for="ob-scheme">Protocol</label>
            <select id="ob-scheme" class="wiz-input">
                <option value="https" selected>HTTPS (default)</option>
                <option value="http">HTTP</option>
            </select>
        </div>
    </div>

    <button class="wiz-btn wiz-btn-next" id="btn-test-conn" onclick="testConnection()" style="margin-top:.5rem">
        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="5"/><path d="M8 5v3l2 1"/></svg>
        Test Connection
    </button>

    <div class="conn-status idle" id="conn-status">
        <span id="conn-icon">
            <svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" opacity=".5"><circle cx="8" cy="8" r="5"/><path d="M6 8h4"/></svg>
        </span>
        <span id="conn-msg">Enter agent details and click Test Connection.</span>
    </div>

    <div class="wiz-nav">
        <a href="/settings.php" class="wiz-btn wiz-btn-back">
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 3L5 8l5 5"/></svg>
            Settings
        </a>
        <button class="wiz-btn wiz-btn-next" onclick="wizNext()" id="btn-step1-next" disabled>
            Next: System Profile
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 3l5 5-5 5"/></svg>
        </button>
    </div>
</div>
</div>

<!-- ══════════════════════════════════════════════════════════════════
     STEP 2 — System Profile
     ══════════════════════════════════════════════════════════════════ -->
<div class="wiz-panel" id="wiz-panel-2">
<div class="wiz-card" style="max-width:960px">
    <div class="wiz-card-header">
        <svg viewBox="0 0 24 24" fill="none"><rect x="2" y="3" width="20" height="7" rx="2" fill="url(#gOb2)"/><rect x="2" y="14" width="20" height="7" rx="2" fill="url(#gOb2)" opacity=".65"/><circle cx="6" cy="6.5" r="1.5" fill="#fff" opacity=".9"/><circle cx="6" cy="17.5" r="1.5" fill="#fff" opacity=".7"/><rect x="10" y="5.5" width="6" height="2" rx=".8" fill="#fff" opacity=".4"/><defs><linearGradient id="gOb2" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#475569"/><stop offset="1" stop-color="#1e293b"/></linearGradient></defs></svg>
        <div>
            <h2>System Profile</h2>
            <p>Hardware inventory auto-detected from the agent. Review the system capabilities below.</p>
        </div>
    </div>

    <div id="profile-loading" style="text-align:center;padding:2rem;color:var(--text-light)">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" style="animation:spin 1s linear infinite;vertical-align:middle;margin-right:.5rem"><circle cx="12" cy="12" r="10" stroke="var(--border-medium)" stroke-width="3"/><path d="M12 2a10 10 0 019.8 8" stroke="var(--mcaster-blue)" stroke-width="3" stroke-linecap="round"/></svg>
        Fetching system profile from agent...
    </div>

    <div id="profile-cards" style="display:none"></div>

    <div class="wiz-nav">
        <button class="wiz-btn wiz-btn-back" onclick="wizPrev()">
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 3L5 8l5 5"/></svg>
            Back
        </button>
        <button class="wiz-btn wiz-btn-next" onclick="wizNext()" id="btn-step2-next" disabled>
            Next: Configure
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 3l5 5-5 5"/></svg>
        </button>
    </div>
</div>
</div>

<!-- ══════════════════════════════════════════════════════════════════
     STEP 3 — Configure
     ══════════════════════════════════════════════════════════════════ -->
<div class="wiz-panel" id="wiz-panel-3">
<div class="wiz-card">
    <div class="wiz-card-header">
        <svg viewBox="0 0 24 24" fill="none"><rect x="6" y="6" width="12" height="12" rx="2" fill="url(#gOb3)"/><rect x="9" y="9" width="6" height="6" rx="1" fill="#fff" opacity=".3"/><g stroke="#64748b" stroke-width="1.5" stroke-linecap="round"><line x1="9" y1="4" x2="9" y2="6"/><line x1="12" y1="4" x2="12" y2="6"/><line x1="15" y1="4" x2="15" y2="6"/><line x1="9" y1="18" x2="9" y2="20"/><line x1="12" y1="18" x2="12" y2="20"/><line x1="15" y1="18" x2="15" y2="20"/><line x1="4" y1="9" x2="6" y2="9"/><line x1="4" y1="12" x2="6" y2="12"/><line x1="4" y1="15" x2="6" y2="15"/><line x1="18" y1="9" x2="20" y2="9"/><line x1="18" y1="12" x2="20" y2="12"/><line x1="18" y1="15" x2="20" y2="15"/></g><defs><linearGradient id="gOb3" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#6366f1"/><stop offset="1" stop-color="#4338ca"/></linearGradient></defs></svg>
        <div>
            <h2>Configure Hypervisor</h2>
            <p>Set the name, resource group, and agent configuration for this hypervisor.</p>
        </div>
    </div>

    <div class="wiz-row-2">
        <div class="wiz-field">
            <label for="ob-name">Hypervisor Name <span style="color:var(--red)">*</span></label>
            <input type="text" id="ob-name" class="wiz-input" placeholder="kvm-3">
            <div class="wiz-hint">Display name in StackSmith. Defaults to detected hostname.</div>
        </div>
        <div class="wiz-field">
            <label for="ob-dns">DNS Alias</label>
            <input type="text" id="ob-dns" class="wiz-input" placeholder="kvm-3.mcaster1.local">
            <div class="wiz-hint">Optional FQDN for this host.</div>
        </div>
    </div>

    <!-- Resource Group -->
    <div class="wiz-row-2">
        <div class="wiz-field">
            <label for="ob-rg">Resource Group</label>
            <select id="ob-rg" class="wiz-input" onchange="toggleNewRg()">
                <option value="">No group</option>
                <option value="__new__">+ Create new group</option>
            </select>
            <div class="wiz-hint">Assign this hypervisor to an existing resource group.</div>
        </div>
        <div class="wiz-field" id="ob-rg-new-field" style="display:none">
            <label for="ob-rg-new">New Group Name</label>
            <input type="text" id="ob-rg-new" class="wiz-input" placeholder="rg-compute-lab">
            <div class="wiz-hint">Will be created automatically on registration.</div>
        </div>
    </div>

    <div style="margin-top:.5rem;margin-bottom:1.5rem;border-top:1px solid var(--border-light);padding-top:1.25rem">
        <div style="display:flex;align-items:center;gap:.5rem;margin-bottom:1rem">
            <span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:6px;background:linear-gradient(135deg,var(--mcaster-blue),var(--mcaster-cyan));color:#fff;font-size:.72rem;font-weight:700">AG</span>
            <span style="font-weight:700;font-size:.95rem;color:var(--text-primary)">Agent Configuration</span>
        </div>

        <div class="wiz-field">
            <label for="ob-poll">Poll Interval</label>
            <select id="ob-poll" class="wiz-input" style="max-width:260px">
                <option value="30">30 seconds</option>
                <option value="60" selected>60 seconds</option>
                <option value="120">2 minutes</option>
                <option value="300">5 minutes</option>
            </select>
            <div class="wiz-hint">How often the agent reports health and inventory data.</div>
        </div>

        <div class="wiz-field">
            <label>Agent Features</label>
            <div class="wiz-check-group">
                <label class="wiz-check">
                    <input type="checkbox" id="ob-feat-vm" checked>
                    <div class="wiz-check-text">
                        <div class="wiz-check-title">VM Inventory</div>
                        <div class="wiz-check-desc">Collect and report virtual machine list, state, and resource usage.</div>
                    </div>
                </label>
                <label class="wiz-check">
                    <input type="checkbox" id="ob-feat-storage" checked>
                    <div class="wiz-check-text">
                        <div class="wiz-check-title">Storage Detection</div>
                        <div class="wiz-check-desc">Detect physical disks, volumes, pools, and usage statistics.</div>
                    </div>
                </label>
                <label class="wiz-check">
                    <input type="checkbox" id="ob-feat-profile" checked>
                    <div class="wiz-check-text">
                        <div class="wiz-check-title">System Profile</div>
                        <div class="wiz-check-desc">Report full hardware profile including CPU, memory, NICs, and GPU.</div>
                    </div>
                </label>
                <label class="wiz-check">
                    <input type="checkbox" id="ob-feat-dns">
                    <div class="wiz-check-text">
                        <div class="wiz-check-title">DNS Statistics</div>
                        <div class="wiz-check-desc">Collect DNS query stats if this host runs a DNS server.</div>
                    </div>
                </label>
            </div>
        </div>

        <div class="wiz-field">
            <label>Roles</label>
            <div class="tag-container" id="roles-container" onclick="document.getElementById('roles-input').focus()">
                <span class="tag-pill" data-role="compute">compute <span class="tag-x" onclick="removeRole(this)">&times;</span></span>
                <input type="text" class="tag-input" id="roles-input" placeholder="Type a role and press Enter...">
            </div>
            <div class="wiz-hint">Common roles: compute, storage, dns, mail, k8s, monitoring, gateway</div>
        </div>
    </div>

    <div class="wiz-nav">
        <button class="wiz-btn wiz-btn-back" onclick="wizPrev()">
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 3L5 8l5 5"/></svg>
            Back
        </button>
        <button class="wiz-btn wiz-btn-next" onclick="wizNext()">
            Next: Review
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 3l5 5-5 5"/></svg>
        </button>
    </div>
</div>
</div>

<!-- ══════════════════════════════════════════════════════════════════
     STEP 4 — Review & Register
     ══════════════════════════════════════════════════════════════════ -->
<div class="wiz-panel" id="wiz-panel-4">
<div class="wiz-card" style="max-width:900px">
    <div class="wiz-card-header">
        <svg viewBox="0 0 24 24" fill="none"><path d="M12 2L3 7.5v9L12 22l9-5.5v-9L12 2z" fill="url(#gOb4)" opacity=".85"/><path d="M10 9l6 3-6 3V9z" fill="#fff"/><defs><linearGradient id="gOb4" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#4ade80"/><stop offset="1" stop-color="#16a34a"/></linearGradient></defs></svg>
        <div>
            <h2>Review &amp; Register</h2>
            <p>Verify all hypervisor details before registering with StackSmith.</p>
        </div>
    </div>

    <table class="wiz-review-table">
        <tbody id="review-body"></tbody>
    </table>

    <div id="register-msg" style="margin-top:1rem;display:none"></div>

    <div class="wiz-nav">
        <button class="wiz-btn wiz-btn-back" onclick="wizPrev()" id="btn-reg-back">
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 3L5 8l5 5"/></svg>
            Back
        </button>
        <button class="wiz-btn wiz-btn-deploy" onclick="registerHypervisor()" id="btn-register">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M12 2L3 7.5v9L12 22l9-5.5v-9L12 2z" fill="none" stroke="#fff" stroke-width="1.8"/><path d="M10 9l6 3-6 3V9z" fill="#fff"/></svg>
            Register Hypervisor
        </button>
    </div>
</div>
</div>

<script src="/app/js/vms-icons.js"></script>
<script src="/app/js/vms-core.js"></script>
<script>
(function() {
    'use strict';

    /* ================================================================
       WIZARD STATE
       ================================================================ */
    var currentStep = 1;
    var totalSteps  = 4;
    var maxVisited  = 1;
    var profileData = null;  // cached agent profile
    var connOk      = false; // connection tested successfully

    var stepIcons = [
        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="5" r="3"/><circle cx="5" cy="19" r="3"/><circle cx="19" cy="19" r="3"/><line x1="12" y1="8" x2="5" y2="16"/><line x1="12" y1="8" x2="19" y2="16"/></svg>',
        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="7" rx="2"/><rect x="2" y="14" width="20" height="7" rx="2"/><circle cx="6" cy="6.5" r="1" fill="currentColor"/><circle cx="6" cy="17.5" r="1" fill="currentColor"/></svg>',
        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="6" y="6" width="12" height="12" rx="2"/><line x1="9" y1="4" x2="9" y2="6"/><line x1="15" y1="4" x2="15" y2="6"/><line x1="9" y1="18" x2="9" y2="20"/><line x1="15" y1="18" x2="15" y2="20"/><line x1="4" y1="9" x2="6" y2="9"/><line x1="4" y1="15" x2="6" y2="15"/><line x1="18" y1="9" x2="20" y2="9"/><line x1="18" y1="15" x2="20" y2="15"/></svg>',
        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2L3 7.5v9L12 22l9-5.5v-9L12 2z"/><path d="M10 9l6 3-6 3V9z" fill="currentColor"/></svg>'
    ];
    var checkSvg = '<svg viewBox="0 0 16 16" fill="currentColor"><path d="M6.5 11.5L3.5 8.5l1-1 2 2 4.5-4.5 1 1z"/></svg>';

    /* ================================================================
       WIZARD NAVIGATION
       ================================================================ */
    window.wizNext = function() {
        if (!validateStep(currentStep)) return;
        if (currentStep < totalSteps) goToStep(currentStep + 1);
    };
    window.wizPrev = function() {
        if (currentStep > 1) goToStep(currentStep - 1);
    };
    window.wizGoTo = function(n) {
        if (n <= maxVisited && n >= 1 && n <= totalSteps) {
            if (n > currentStep && !validateStep(currentStep)) return;
            goToStep(n);
        }
    };

    function goToStep(n) {
        var cur = document.getElementById('wiz-panel-' + currentStep);
        if (cur) cur.classList.remove('active');

        currentStep = n;
        if (n > maxVisited) maxVisited = n;

        var tgt = document.getElementById('wiz-panel-' + n);
        if (tgt) tgt.classList.add('active');

        updateStepIndicators();

        if (n === 2) fetchProfile();
        if (n === 3) { prefillConfig(); loadResourceGroups(); }
        if (n === 4) buildReview();

        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function updateStepIndicators() {
        for (var i = 1; i <= totalSteps; i++) {
            var item = document.querySelector('.wiz-step-item[data-step="' + i + '"]');
            if (!item) continue;
            item.classList.remove('active', 'completed');
            if (i === currentStep) item.classList.add('active');
            else if (i < currentStep) item.classList.add('completed');

            var circle = item.querySelector('.wiz-step-circle');
            circle.innerHTML = (i < currentStep) ? checkSvg : (stepIcons[i - 1] || '');
        }
        for (var j = 1; j < totalSteps; j++) {
            var line = document.getElementById('wiz-line-' + j);
            if (line) {
                if (j < currentStep) line.classList.add('completed');
                else line.classList.remove('completed');
                line.style.background = (j < currentStep) ? 'var(--dnas-green)' : 'var(--border-light)';
            }
        }
    }

    /* ================================================================
       VALIDATION
       ================================================================ */
    function validateStep(n) {
        if (n === 1) {
            if (!connOk) {
                ssToast('Please test the connection first', 'error');
                return false;
            }
            return true;
        }
        if (n === 2) {
            if (!profileData) {
                ssToast('Profile data not loaded yet', 'error');
                return false;
            }
            return true;
        }
        if (n === 3) {
            var name = document.getElementById('ob-name').value.trim();
            if (!name) {
                ssToast('Hypervisor name is required', 'error');
                document.getElementById('ob-name').focus();
                return false;
            }
            return true;
        }
        return true;
    }

    /* ================================================================
       STEP 1 — TEST CONNECTION
       ================================================================ */
    window.testConnection = function() {
        var ip     = document.getElementById('ob-ip').value.trim();
        var port   = document.getElementById('ob-port').value.trim() || '9590';
        var token  = document.getElementById('ob-token').value.trim();
        var scheme = document.getElementById('ob-scheme').value;

        if (!ip) {
            ssToast('IP address or hostname is required', 'error');
            document.getElementById('ob-ip').focus();
            return;
        }

        var statusEl = document.getElementById('conn-status');
        var iconEl   = document.getElementById('conn-icon');
        var msgEl    = document.getElementById('conn-msg');
        var btn      = document.getElementById('btn-test-conn');

        statusEl.className = 'conn-status testing';
        iconEl.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" style="animation:spin 1s linear infinite"><circle cx="12" cy="12" r="10" stroke="var(--border-medium)" stroke-width="3"/><path d="M12 2a10 10 0 019.8 8" stroke="var(--mcaster-blue)" stroke-width="3" stroke-linecap="round"/></svg>';
        msgEl.textContent = 'Testing connection to ' + scheme + '://' + ip + ':' + port + '/health ...';
        btn.disabled = true;

        var url = window.location.pathname + '?proxy=1'
            + '&ip=' + encodeURIComponent(ip)
            + '&port=' + encodeURIComponent(port)
            + '&token=' + encodeURIComponent(token)
            + '&path=health'
            + '&scheme=' + encodeURIComponent(scheme);

        fetch(url, { credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(d) {
                btn.disabled = false;
                if (d.error) {
                    statusEl.className = 'conn-status fail';
                    iconEl.innerHTML = '<svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="5"/><line x1="6" y1="6" x2="10" y2="10"/><line x1="10" y1="6" x2="6" y2="10"/></svg>';
                    msgEl.textContent = 'Connection failed: ' + d.error;
                    connOk = false;
                    document.getElementById('btn-step1-next').disabled = true;
                } else if (d.status >= 200 && d.status < 400) {
                    statusEl.className = 'conn-status ok';
                    iconEl.innerHTML = '<svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="8" cy="8" r="5"/><path d="M5.5 8l2 2 3-3"/></svg>';
                    var agentVer = (d.data && d.data.version) ? ' (Agent v' + d.data.version + ')' : '';
                    msgEl.textContent = 'Agent is online and responding.' + agentVer;
                    connOk = true;
                    document.getElementById('btn-step1-next').disabled = false;
                    ssToast('Agent connected successfully', 'success');
                } else {
                    statusEl.className = 'conn-status fail';
                    iconEl.innerHTML = '<svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="5"/><line x1="6" y1="6" x2="10" y2="10"/><line x1="10" y1="6" x2="6" y2="10"/></svg>';
                    msgEl.textContent = 'Agent returned HTTP ' + d.status + '. Check the address and port.';
                    connOk = false;
                    document.getElementById('btn-step1-next').disabled = true;
                }
            })
            .catch(function(e) {
                btn.disabled = false;
                statusEl.className = 'conn-status fail';
                iconEl.innerHTML = '<svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="5"/><line x1="6" y1="6" x2="10" y2="10"/><line x1="10" y1="6" x2="6" y2="10"/></svg>';
                msgEl.textContent = 'Network error: ' + e.message;
                connOk = false;
                document.getElementById('btn-step1-next').disabled = true;
            });
    };

    /* ================================================================
       STEP 2 — FETCH PROFILE
       ================================================================ */
    function fetchProfile() {
        if (profileData) { renderProfile(profileData); return; }

        var ip     = document.getElementById('ob-ip').value.trim();
        var port   = document.getElementById('ob-port').value.trim() || '9590';
        var token  = document.getElementById('ob-token').value.trim();
        var scheme = document.getElementById('ob-scheme').value;

        document.getElementById('profile-loading').style.display = 'block';
        document.getElementById('profile-cards').style.display = 'none';

        var url = window.location.pathname + '?proxy=1'
            + '&ip=' + encodeURIComponent(ip)
            + '&port=' + encodeURIComponent(port)
            + '&token=' + encodeURIComponent(token)
            + '&path=profile'
            + '&scheme=' + encodeURIComponent(scheme);

        fetch(url, { credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(d) {
                document.getElementById('profile-loading').style.display = 'none';
                if (d.error) {
                    document.getElementById('profile-cards').style.display = 'block';
                    document.getElementById('profile-cards').innerHTML = '<p style="color:var(--red);text-align:center;padding:1.5rem">Failed to fetch profile: ' + esc(d.error) + '</p>';
                    return;
                }
                profileData = d.data || d;
                renderProfile(profileData);
                document.getElementById('btn-step2-next').disabled = false;
            })
            .catch(function(e) {
                document.getElementById('profile-loading').style.display = 'none';
                document.getElementById('profile-cards').style.display = 'block';
                document.getElementById('profile-cards').innerHTML = '<p style="color:var(--red);text-align:center;padding:1.5rem">Network error: ' + esc(e.message) + '</p>';
            });
    }

    function renderProfile(p) {
        var el = document.getElementById('profile-cards');
        el.style.display = 'block';

        var sys  = p.system || {};
        var cpu  = p.cpu || {};
        var mem  = p.memory || {};
        var disks = p.disks || [];
        var nets  = p.network || p.nics || [];
        var gpu   = p.gpu || {};
        var hv    = p.hypervisor || {};
        var svcs  = p.services || [];

        var html = '<div class="profile-grid">';

        // System card
        html += profileCard(IC.server, 'System', [
            row('Hostname', sys.hostname || p.hostname || '--'),
            row('OS', sys.os || sys.distro || '--'),
            row('Kernel', sys.kernel || '--'),
            row('Architecture', sys.arch || sys.architecture || '--')
        ]);

        // CPU card
        html += profileCard(IC.cpu, 'CPU', [
            row('Model', cpu.model || '--'),
            row('Cores', cpu.cores || cpu.count || '--'),
            row('Threads', cpu.threads || '--'),
            row('Sockets', cpu.sockets || '--'),
            row('MHz', cpu.mhz || cpu.frequency || '--')
        ]);

        // Memory card
        html += profileCard(IC.ram, 'Memory', [
            row('Total RAM', formatBytes(mem.total || mem.total_bytes) || mem.total_gb ? mem.total_gb + ' GB' : '--'),
            row('DIMMs', mem.dimms || mem.slots || '--'),
            row('Swap', formatBytes(mem.swap || mem.swap_bytes) || mem.swap_gb ? mem.swap_gb + ' GB' : '--')
        ]);

        // Disk cards
        if (disks.length) {
            disks.forEach(function(d) {
                var typeLower = (d.type || d.transport || '').toLowerCase();
                var badgeClass = 'disk-badge-hdd';
                var badgeLabel = 'HDD';
                if (typeLower.indexOf('nvme') !== -1) { badgeClass = 'disk-badge-nvme'; badgeLabel = 'NVMe'; }
                else if (typeLower.indexOf('ssd') !== -1 || typeLower.indexOf('flash') !== -1) { badgeClass = 'disk-badge-ssd'; badgeLabel = 'SSD'; }

                html += profileCard(IC.disk, 'Disk: ' + esc(d.name || d.device || 'Unknown'), [
                    '<div class="profile-card-row"><span class="label">Type</span><span class="value"><span class="disk-badge ' + badgeClass + '">' + badgeLabel + '</span></span></div>',
                    row('Size', d.size || d.size_gb ? d.size_gb + ' GB' : '--'),
                    row('Model', d.model || '--'),
                    row('Serial', d.serial || '--'),
                    row('Transport', d.transport || '--')
                ]);
            });
        } else {
            html += profileCard(IC.disk, 'Disks', [
                '<div class="profile-card-row"><span class="label" style="color:var(--text-light)">No disk data reported</span></div>'
            ]);
        }

        // Network cards
        if (nets.length) {
            nets.forEach(function(n) {
                html += profileCard(IC.network, 'NIC: ' + esc(n.name || n.interface || 'Unknown'), [
                    row('MAC', n.mac || '--'),
                    row('IP', n.ip || n.ipv4 || '--'),
                    row('Speed', n.speed || '--'),
                    row('State', n.state || n.status || '--')
                ]);
            });
        } else {
            html += profileCard(IC.network, 'Network', [
                '<div class="profile-card-row"><span class="label" style="color:var(--text-light)">No network data reported</span></div>'
            ]);
        }

        // GPU card
        if (gpu.name || gpu.model) {
            html += profileCard(
                '<svg class="si-detail" viewBox="0 0 24 24"><rect x="2" y="6" width="20" height="12" rx="3" fill="url(#gGpu)"/><rect x="5" y="9" width="6" height="6" rx="1" fill="#fff" opacity=".3"/><rect x="13" y="9" width="6" height="2" rx=".5" fill="#fff" opacity=".5"/><rect x="13" y="13" width="4" height="2" rx=".5" fill="#fff" opacity=".3"/><defs><linearGradient id="gGpu" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#ec4899"/><stop offset="1" stop-color="#be185d"/></linearGradient></defs></svg>',
                'GPU', [
                    row('Name', gpu.name || gpu.model || '--'),
                    row('VRAM', gpu.vram || gpu.memory || '--'),
                    row('Driver', gpu.driver || '--')
                ]);
        }

        // Hypervisor card
        var hvType = (hv.type || hv.platform || 'none').toLowerCase();
        var hvBadgeClass = 'hv-type-none';
        if (hvType === 'kvm' || hvType === 'qemu' || hvType === 'libvirt') hvBadgeClass = 'hv-type-kvm';
        else if (hvType === 'hyperv' || hvType === 'hyper-v') hvBadgeClass = 'hv-type-hyperv';
        else if (hvType === 'proxmox') hvBadgeClass = 'hv-type-proxmox';
        else if (hvType === 'vbox' || hvType === 'virtualbox') hvBadgeClass = 'hv-type-vbox';

        html += profileCard(IC.shield, 'Hypervisor', [
            '<div class="profile-card-row"><span class="label">Type</span><span class="value"><span class="hv-type-badge ' + hvBadgeClass + '">' + esc(hv.type || hv.platform || 'None') + '</span></span></div>',
            row('Version', hv.version || '--'),
            row('VM Count', hv.vm_count != null ? hv.vm_count : '--'),
            row('Capabilities', hv.capabilities || '--')
        ]);

        // Services card
        if (svcs.length) {
            var svcRows = [];
            svcs.forEach(function(s) {
                var sName = typeof s === 'string' ? s : (s.name || s.service || '');
                var sActive = typeof s === 'string' ? true : (s.active || s.status === 'active' || s.running);
                var dotClass = sActive ? 'svc-dot-active' : 'svc-dot-inactive';
                svcRows.push('<div class="profile-card-row"><span class="label"><span class="svc-dot ' + dotClass + '"></span>' + esc(sName) + '</span><span class="value">' + (sActive ? 'active' : 'inactive') + '</span></div>');
            });
            html += profileCard(IC.cloud, 'Services', svcRows);
        }

        html += '</div>';
        el.innerHTML = html;
    }

    function profileCard(icon, title, rows) {
        var h = '<div class="profile-card">';
        h += '<div class="profile-card-header">' + icon + '<h3>' + title + '</h3></div>';
        for (var i = 0; i < rows.length; i++) h += rows[i];
        h += '</div>';
        return h;
    }

    function row(label, value) {
        return '<div class="profile-card-row"><span class="label">' + esc(String(label)) + '</span><span class="value">' + esc(String(value)) + '</span></div>';
    }

    function formatBytes(b) {
        if (!b || isNaN(b)) return '';
        b = parseInt(b);
        if (b < 1024) return b + ' B';
        if (b < 1048576) return (b / 1024).toFixed(1) + ' KB';
        if (b < 1073741824) return (b / 1048576).toFixed(1) + ' MB';
        return (b / 1073741824).toFixed(1) + ' GB';
    }

    /* ================================================================
       STEP 3 — CONFIGURE
       ================================================================ */
    function prefillConfig() {
        if (!profileData) return;
        var sys = profileData.system || {};
        var nameField = document.getElementById('ob-name');
        if (!nameField.value.trim()) {
            nameField.value = sys.hostname || profileData.hostname || '';
        }
        var dnsField = document.getElementById('ob-dns');
        if (!dnsField.value.trim()) {
            var hostname = sys.hostname || profileData.hostname || '';
            if (hostname) dnsField.value = hostname + '.mcaster1.local';
        }
    }

    function loadResourceGroups() {
        var sel = document.getElementById('ob-rg');
        // Preserve current selection
        var curVal = sel.value;

        fetch('/api/resource-groups/v1/index.php?action=list', { credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (!d || !d.groups) return;
                // Rebuild options
                sel.innerHTML = '<option value="">No group</option><option value="__new__">+ Create new group</option>';
                d.groups.forEach(function(g) {
                    var opt = document.createElement('option');
                    opt.value = g.id;
                    opt.textContent = g.name + (g.description ? ' -- ' + g.description : '');
                    sel.appendChild(opt);
                });
                if (curVal) sel.value = curVal;
            });
    }

    window.toggleNewRg = function() {
        var sel = document.getElementById('ob-rg');
        document.getElementById('ob-rg-new-field').style.display = (sel.value === '__new__') ? 'block' : 'none';
    };

    /* ── Role tags ── */
    document.getElementById('roles-input').addEventListener('keydown', function(e) {
        if (e.key === 'Enter' || e.key === ',') {
            e.preventDefault();
            var val = this.value.trim().replace(/,/g, '');
            if (!val) return;
            addRoleTag(val);
            this.value = '';
        }
    });

    function addRoleTag(role) {
        role = role.toLowerCase().replace(/[^a-z0-9_-]/g, '');
        if (!role) return;
        var container = document.getElementById('roles-container');
        // Check duplicate
        var existing = container.querySelectorAll('.tag-pill');
        for (var i = 0; i < existing.length; i++) {
            if (existing[i].dataset.role === role) return;
        }
        var pill = document.createElement('span');
        pill.className = 'tag-pill';
        pill.dataset.role = role;
        pill.innerHTML = esc(role) + ' <span class="tag-x" onclick="removeRole(this)">&times;</span>';
        container.insertBefore(pill, document.getElementById('roles-input'));
    }

    window.removeRole = function(el) {
        el.parentElement.remove();
    };

    function getRoles() {
        var pills = document.querySelectorAll('#roles-container .tag-pill');
        var roles = [];
        pills.forEach(function(p) { roles.push(p.dataset.role); });
        return roles;
    }

    function getFeatures() {
        var feats = [];
        if (document.getElementById('ob-feat-vm').checked) feats.push('vm_inventory');
        if (document.getElementById('ob-feat-storage').checked) feats.push('storage_detect');
        if (document.getElementById('ob-feat-profile').checked) feats.push('profile');
        if (document.getElementById('ob-feat-dns').checked) feats.push('dns_stats');
        return feats;
    }

    /* ================================================================
       STEP 4 — REVIEW
       ================================================================ */
    function buildReview() {
        var ip     = document.getElementById('ob-ip').value.trim();
        var port   = document.getElementById('ob-port').value.trim();
        var scheme = document.getElementById('ob-scheme').value;
        var name   = document.getElementById('ob-name').value.trim();
        var dns    = document.getElementById('ob-dns').value.trim();
        var rgSel  = document.getElementById('ob-rg');
        var rgText = rgSel.value === '__new__' ? ('New: ' + document.getElementById('ob-rg-new').value.trim()) : (rgSel.options[rgSel.selectedIndex] ? rgSel.options[rgSel.selectedIndex].text : 'None');
        if (!rgSel.value) rgText = 'None';

        var sys = (profileData && profileData.system) ? profileData.system : {};
        var cpuP = (profileData && profileData.cpu) ? profileData.cpu : {};
        var memP = (profileData && profileData.memory) ? profileData.memory : {};
        var hvP  = (profileData && profileData.hypervisor) ? profileData.hypervisor : {};
        var disksP = (profileData && profileData.disks) ? profileData.disks : [];

        var totalDisk = 0;
        disksP.forEach(function(d) { totalDisk += parseFloat(d.size_gb || 0); });

        var rows = '';
        rows += '<tr><td colspan="2" class="wiz-review-section">Connection</td></tr>';
        rows += reviewRow('Address', scheme + '://' + ip + ':' + port);
        rows += reviewRow('Agent Auth', document.getElementById('ob-token').value ? 'Token configured' : 'No token');

        rows += '<tr><td colspan="2" class="wiz-review-section">Identity</td></tr>';
        rows += reviewRow('Name', name);
        rows += reviewRow('DNS Alias', dns || '--');
        rows += reviewRow('Resource Group', rgText);

        rows += '<tr><td colspan="2" class="wiz-review-section">Hardware</td></tr>';
        rows += reviewRow('OS', sys.os || sys.distro || '--');
        rows += reviewRow('Kernel', sys.kernel || '--');
        rows += reviewRow('CPU', (cpuP.model || '--') + ' (' + (cpuP.cores || '?') + ' cores)');
        rows += reviewRow('Memory', memP.total_gb ? memP.total_gb + ' GB' : formatBytes(memP.total || memP.total_bytes) || '--');
        rows += reviewRow('Disks', disksP.length + ' device' + (disksP.length !== 1 ? 's' : '') + (totalDisk ? ' (' + totalDisk.toFixed(0) + ' GB total)' : ''));

        rows += '<tr><td colspan="2" class="wiz-review-section">Hypervisor</td></tr>';
        rows += reviewRow('Type', hvP.type || hvP.platform || 'None');
        rows += reviewRow('Version', hvP.version || '--');
        rows += reviewRow('VM Count', hvP.vm_count != null ? hvP.vm_count : '--');

        rows += '<tr><td colspan="2" class="wiz-review-section">Agent Config</td></tr>';
        rows += reviewRow('Poll Interval', document.getElementById('ob-poll').value + ' seconds');
        rows += reviewRow('Features', getFeatures().join(', ') || 'None');
        rows += reviewRow('Roles', getRoles().join(', ') || 'None');

        document.getElementById('review-body').innerHTML = rows;
    }

    function reviewRow(label, value) {
        return '<tr><td>' + esc(String(label)) + '</td><td>' + esc(String(value)) + '</td></tr>';
    }

    /* ================================================================
       REGISTER
       ================================================================ */
    window.registerHypervisor = function() {
        var btn     = document.getElementById('btn-register');
        var back    = document.getElementById('btn-reg-back');
        var msgEl   = document.getElementById('register-msg');
        btn.disabled  = true;
        back.disabled = true;
        msgEl.style.display = 'block';
        msgEl.innerHTML = '<div class="conn-status testing"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" style="animation:spin 1s linear infinite"><circle cx="12" cy="12" r="10" stroke="var(--border-medium)" stroke-width="3"/><path d="M12 2a10 10 0 019.8 8" stroke="var(--mcaster-blue)" stroke-width="3" stroke-linecap="round"/></svg> Registering hypervisor...</div>';

        var sys = (profileData && profileData.system) ? profileData.system : {};
        var cpuP = (profileData && profileData.cpu) ? profileData.cpu : {};
        var memP = (profileData && profileData.memory) ? profileData.memory : {};
        var hvP  = (profileData && profileData.hypervisor) ? profileData.hypervisor : {};
        var disksP = (profileData && profileData.disks) ? profileData.disks : [];
        var totalDisk = 0;
        disksP.forEach(function(d) { totalDisk += parseFloat(d.size_gb || 0); });

        var rgSel = document.getElementById('ob-rg');

        var payload = {
            name: document.getElementById('ob-name').value.trim(),
            host: document.getElementById('ob-ip').value.trim(),
            port: parseInt(document.getElementById('ob-port').value) || 9590,
            token: document.getElementById('ob-token').value.trim(),
            scheme: document.getElementById('ob-scheme').value,
            dns: document.getElementById('ob-dns').value.trim(),
            hypervisor_type: hvP.type || hvP.platform || 'kvm',
            os: sys.os || sys.distro || '',
            cpu_model: cpuP.model || '',
            cores: parseInt(cpuP.cores || cpuP.count || 0),
            ram_gb: parseInt(memP.total_gb || 0),
            disk_gb: Math.round(totalDisk),
            poll_interval: parseInt(document.getElementById('ob-poll').value) || 60,
            features: getFeatures().join(','),
            roles: getRoles().join(',')
        };

        if (rgSel.value === '__new__') {
            payload.resource_group_new = document.getElementById('ob-rg-new').value.trim();
        } else if (rgSel.value && rgSel.value !== '') {
            payload.resource_group_id = rgSel.value;
        }

        fetch(window.location.pathname + '?register=1', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
            credentials: 'same-origin'
        })
        .then(function(r) { return r.json(); })
        .then(function(d) {
            if (d.error) {
                msgEl.innerHTML = '<div class="conn-status fail"><svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="5"/><line x1="6" y1="6" x2="10" y2="10"/><line x1="10" y1="6" x2="6" y2="10"/></svg> Registration failed: ' + esc(d.error) + '</div>';
                btn.disabled = false;
                back.disabled = false;
                ssToast('Registration failed', 'error');
            } else {
                msgEl.innerHTML = '<div class="conn-status ok"><svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="8" cy="8" r="5"/><path d="M5.5 8l2 2 3-3"/></svg> Hypervisor "' + esc(payload.name) + '" registered successfully! Host ID: ' + d.host_id + '</div>';
                ssToast('Hypervisor registered successfully', 'success');
                btn.textContent = 'Go to Virtual Machines';
                btn.disabled = false;
                btn.onclick = function() { window.location.href = '/virtual-machines.php'; };
                back.disabled = false;
            }
        })
        .catch(function(e) {
            msgEl.innerHTML = '<div class="conn-status fail"><svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="5"/><line x1="6" y1="6" x2="10" y2="10"/><line x1="10" y1="6" x2="6" y2="10"/></svg> Network error: ' + esc(e.message) + '</div>';
            btn.disabled = false;
            back.disabled = false;
            ssToast('Registration failed', 'error');
        });
    };

    /* ================================================================
       INIT
       ================================================================ */
    updateStepIndicators();

})();
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>/* no auto-init, wizard starts on user action */</script>

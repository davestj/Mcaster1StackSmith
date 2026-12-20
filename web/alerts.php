<?php
/**
 * alerts.php — Alerts & Policies (native).
 *
 * Replaces the old AlertManager <iframe> (which was mixed-content-blocked: an
 * http:// frame inside an https:// page renders blank in every modern browser)
 * with a real management surface:
 *   - a server-side proxied LIVE feed from AlertManager v2  (no mixed content)
 *   - native CRUD for StackSmith's own `alert_rules`        (44 orphan rows, no UI before)
 *   - `alert_history` with acknowledge
 *   - active silences: list / create / expire via the AlertManager v2 API
 *
 * Writes are admin-gated (mirrors users.php). Reads are open to any authed user.
 */

/* ── AJAX/JSON write handler — MUST run before header.php (JSON only) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_once __DIR__ . '/app/inc/config.php';
    require_once __DIR__ . '/app/inc/traits.db.class.php';
    require_once __DIR__ . '/app/inc/auth.php';
    header('Content-Type: application/json');

    $me = ss_current_user();
    if (!$me) { http_response_code(401); echo json_encode(['error' => 'unauthorized']); exit; }
    if (($me['role'] ?? '') !== 'admin') { http_response_code(403); echo json_encode(['error' => 'admin role required to manage alerts']); exit; }
    $uid = (int) ($me['user_id'] ?? 0);   // sessions.user_id — NOT $me['id'] (that is the session PK)

    // audit_log() global helper does not exist app-wide, so write the row directly.
    $audit = function (string $action, string $eid, string $details) use ($uid) {
        db_run("INSERT INTO audit_log (user_id,action,entity_type,entity_id,details,ip_address) VALUES (?,?,?,?,?,?)",
            [$uid ?: null, $action, 'alert', $eid, $details, $_SERVER['REMOTE_ADDR'] ?? '']);
    };

    // AlertManager base + a small server-side call helper (fixes the mixed-content iframe).
    $am_base = rtrim(db_scalar("SELECT setting_value FROM settings WHERE setting_key='alertmanager_url'") ?: 'http://10.3.3.4:30903', '/');
    $am_call = function (string $method, string $path, ?array $body = null) use ($am_base) {
        $ch = curl_init($am_base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
        return [$code, $resp, $cerr];
    };

    $conds = ['container_down','container_restart','high_cpu','high_memory','high_disk','image_vuln','cert_expiry','custom'];
    $err   = fn($m) => print(json_encode(['error' => $m]));

    try {
        $a = $_POST['action'];

        /* ── native alert_rules CRUD ── */
        if ($a === 'rule-create' || $a === 'rule-update') {
            $name   = trim($_POST['name'] ?? '');
            $ct     = in_array($_POST['condition_type'] ?? '', $conds, true) ? $_POST['condition_type'] : '';
            $thr    = trim($_POST['threshold'] ?? '');
            $tgt    = trim($_POST['target'] ?? '');
            $nemail = trim($_POST['notify_email'] ?? '');
            $nsms   = trim($_POST['notify_sms'] ?? '');
            $cd     = max(0, (int) ($_POST['cooldown_mins'] ?? 15));
            if ($name === '' || strlen($name) > 200)          { $err('name required (max 200 chars)'); exit; }
            if ($ct === '')                                   { $err('invalid condition_type'); exit; }
            if ($nemail !== '' && !filter_var($nemail, FILTER_VALIDATE_EMAIL)) { $err('invalid notify email'); exit; }

            if ($a === 'rule-create') {
                db_run("INSERT INTO alert_rules (name,condition_type,threshold,target,notify_email,notify_sms,cooldown_mins,is_active)
                        VALUES (?,?,?,?,?,?,?,1)",
                    [$name, $ct, $thr ?: null, $tgt ?: null, $nemail ?: null, $nsms ?: null, $cd]);
                $id = db_last_id();
                $audit('alert.rule.create', (string) $id, "$name ($ct)");
                echo json_encode(['ok' => true, 'output' => "created rule #$id"]); exit;
            }
            $id = (int) ($_POST['id'] ?? 0);
            if (!$id) { $err('missing id'); exit; }
            db_run("UPDATE alert_rules SET name=?,condition_type=?,threshold=?,target=?,notify_email=?,notify_sms=?,cooldown_mins=? WHERE id=?",
                [$name, $ct, $thr ?: null, $tgt ?: null, $nemail ?: null, $nsms ?: null, $cd, $id]);
            $audit('alert.rule.update', (string) $id, "$name ($ct)");
            echo json_encode(['ok' => true, 'output' => 'updated']); exit;
        }
        if ($a === 'rule-toggle') {
            $id = (int) ($_POST['id'] ?? 0);
            if (!$id) { $err('missing id'); exit; }
            db_run("UPDATE alert_rules SET is_active = 1 - is_active WHERE id=?", [$id]);
            $audit('alert.rule.toggle', (string) $id, '');
            echo json_encode(['ok' => true, 'output' => 'toggled']); exit;
        }
        if ($a === 'rule-delete') {
            $id = (int) ($_POST['id'] ?? 0);
            if (!$id) { $err('missing id'); exit; }
            db_run("DELETE FROM alert_rules WHERE id=?", [$id]);
            $audit('alert.rule.delete', (string) $id, '');
            echo json_encode(['ok' => true, 'output' => 'deleted']); exit;
        }
        if ($a === 'rule-dedupe') {
            // Keep the lowest id for each identical (name,condition_type,threshold,target); drop the rest.
            $all = db_rows("SELECT id,name,condition_type,threshold,target FROM alert_rules ORDER BY id");
            $seen = []; $del = [];
            foreach ($all as $r) {
                $k = implode('|', [$r['name'], $r['condition_type'], $r['threshold'] ?? '', $r['target'] ?? '']);
                if (isset($seen[$k])) $del[] = (int) $r['id']; else $seen[$k] = (int) $r['id'];
            }
            if ($del) {
                $in = implode(',', array_fill(0, count($del), '?'));
                db_run("DELETE FROM alert_rules WHERE id IN ($in)", $del);
            }
            $audit('alert.rule.dedupe', '', count($del) . ' duplicate rule(s) removed');
            echo json_encode(['ok' => true, 'output' => count($del) . ' duplicate rule(s) removed', 'removed' => count($del)]); exit;
        }

        /* ── alert_history acknowledge ── */
        if ($a === 'history-ack') {
            $id = (int) ($_POST['id'] ?? 0);
            if (!$id) { $err('missing id'); exit; }
            db_run("UPDATE alert_history SET acknowledged_by=?, acknowledged_at=NOW() WHERE id=? AND acknowledged_at IS NULL",
                [$uid ?: null, $id]);
            $audit('alert.ack', (string) $id, '');
            echo json_encode(['ok' => true, 'output' => 'acknowledged']); exit;
        }

        /* ── AlertManager silences ── */
        if ($a === 'silence-create') {
            $alertname = trim($_POST['alertname'] ?? '');
            $hours     = min(720, max(1, (int) ($_POST['hours'] ?? 4)));
            $comment   = trim($_POST['comment'] ?? '') ?: 'silenced from StackSmith';
            if ($alertname === '') { $err('alertname required'); exit; }
            $payload = [
                'matchers'  => [['name' => 'alertname', 'value' => $alertname, 'isRegex' => false, 'isEqual' => true]],
                'startsAt'  => gmdate('Y-m-d\TH:i:s.000\Z'),
                'endsAt'    => gmdate('Y-m-d\TH:i:s.000\Z', time() + $hours * 3600),
                'createdBy' => (string) ($me['username'] ?? 'stacksmith'),
                'comment'   => $comment,
            ];
            [$code, $resp, $cerr] = $am_call('POST', '/api/v2/silences', $payload);
            if ($code < 200 || $code >= 300) { $err("AlertManager rejected the silence (HTTP $code) $cerr"); exit; }
            $sid = json_decode((string) $resp, true)['silenceID'] ?? '';
            $audit('alert.silence.create', (string) $sid, "alertname=$alertname {$hours}h");
            echo json_encode(['ok' => true, 'output' => "silenced $alertname for {$hours}h", 'silenceID' => $sid]); exit;
        }
        if ($a === 'silence-expire') {
            $sid = trim($_POST['silence_id'] ?? '');
            if ($sid === '') { $err('silence_id required'); exit; }
            [$code, $resp, $cerr] = $am_call('DELETE', '/api/v2/silence/' . rawurlencode($sid));
            if ($code < 200 || $code >= 300) { $err("AlertManager rejected the expire (HTTP $code) $cerr"); exit; }
            $audit('alert.silence.expire', (string) $sid, '');
            echo json_encode(['ok' => true, 'output' => 'silence expired']); exit;
        }

        $err('unknown action'); exit;
    } catch (\Throwable $e) {
        echo json_encode(['error' => $e->getMessage()]); exit;
    }
}

$page_id = 'alerts'; $page_title = 'Alerts & Policies';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
$isAdmin = ($user['role'] ?? '') === 'admin';

/* ── read-side helpers ── */
if (!function_exists('am_get')) {
    function am_get(string $base, string $path): ?array {
        $ch = curl_init(rtrim($base, '/') . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $r    = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code < 200 || $code >= 300 || $r === false) return null;
        $d = json_decode($r, true);
        return is_array($d) ? $d : null;
    }
}
if (!function_exists('ss_ago')) {
    function ss_ago(?string $iso): string {
        if (!$iso) return '';
        $t = strtotime($iso);
        if ($t === false) return '';
        $d = max(0, time() - $t);
        if ($d < 60)    return $d . 's';
        if ($d < 3600)  return floor($d / 60) . 'm';
        if ($d < 86400) return floor($d / 3600) . 'h';
        return floor($d / 86400) . 'd';
    }
}

$am_base   = rtrim(db_scalar("SELECT setting_value FROM settings WHERE setting_key='alertmanager_url'") ?: 'http://10.3.3.4:30903', '/');
$am_alerts = am_get($am_base, '/api/v2/alerts');           // null == AlertManager unreachable
$am_sil    = am_get($am_base, '/api/v2/silences');
$am_up     = $am_alerts !== null;

// severity buckets from live alerts
$sevRank = ['critical' => 0, 'warning' => 0, 'info' => 0, 'none' => 0, 'other' => 0];
if (is_array($am_alerts)) {
    foreach ($am_alerts as $al) {
        $s = strtolower($al['labels']['severity'] ?? 'other');
        if (!isset($sevRank[$s])) $s = 'other';
        $sevRank[$s]++;
    }
}
$activeSilences = is_array($am_sil) ? array_values(array_filter($am_sil, fn($s) => ($s['status']['state'] ?? '') === 'active')) : [];

$rules       = db_rows("SELECT * FROM alert_rules ORDER BY condition_type, name, id");
$activeRules = (int) db_scalar("SELECT COUNT(*) FROM alert_rules WHERE is_active=1");
$dupCount    = (int) db_scalar("SELECT COALESCE(SUM(c-1),0) FROM (SELECT COUNT(*) c FROM alert_rules GROUP BY name,condition_type,IFNULL(threshold,''),IFNULL(target,'')) t");
$history     = db_rows("SELECT h.*, u.username ack_user FROM alert_history h LEFT JOIN users u ON h.acknowledged_by=u.id ORDER BY h.created_at DESC LIMIT 50");

function sev_badge(string $s): string {
    $s = strtolower($s);
    $map = ['critical' => 'badge-red', 'emergency' => 'badge-red', 'warning' => 'badge-orange', 'info' => 'badge-blue', 'none' => 'badge-gray'];
    return $map[$s] ?? 'badge-gray';
}
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-comms.php'; ?>
<main class="ec2-main" style="padding:1rem">

<div class="page-header" style="display:flex;justify-content:space-between;align-items:center">
  <div><h1>Alerts &amp; Policies</h1><p>Live AlertManager feed, native StackSmith alert rules, silences &amp; history<?= $isAdmin ? '' : ' · read-only (admin role required to manage)' ?></p></div>
  <?php if ($isAdmin): ?><button class="btn btn-primary btn-sm" onclick="openRule()">+ New Rule</button><?php endif; ?>
</div>

<div class="grid-4" style="margin-bottom:1rem">
  <div class="stat-card"><div class="stat-value" style="color:<?= $am_up ? ($sevRank['critical'] ? '#ef4444' : ($sevRank['warning'] ? '#f59e0b' : '#22c55e')) : 'var(--text-secondary)' ?>"><?= $am_up ? count($am_alerts) : '—' ?></div><div class="stat-label">Firing (AlertManager)</div></div>
  <div class="stat-card"><div class="stat-value" style="color:#ef4444"><?= $sevRank['critical'] ?></div><div class="stat-label">Critical</div></div>
  <div class="stat-card"><div class="stat-value"><?= $activeRules ?></div><div class="stat-label">Active Rules</div></div>
  <div class="stat-card"><div class="stat-value"><?= count($activeSilences) ?></div><div class="stat-label">Active Silences</div></div>
</div>

<!-- ── Live AlertManager feed ── -->
<div class="card" style="margin-bottom:1rem">
  <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
    <span>AlertManager — Live Feed</span>
    <span class="badge <?= $am_up ? 'badge-green' : 'badge-red' ?>"><?= $am_up ? 'connected' : 'unreachable' ?></span>
  </div>
  <?php if (!$am_up): ?>
    <div style="padding:1rem;font-size:.85rem;color:var(--text-secondary)">Could not reach AlertManager at <code><?= h($am_base) ?></code>. Check the <code>alertmanager_url</code> setting and that the service is up.</div>
  <?php elseif (!count($am_alerts)): ?>
    <div style="padding:1rem;font-size:.85rem;color:var(--dnas-green)">No alerts firing. All clear.</div>
  <?php else: ?>
    <div class="ec2-grid-container">
    <table class="ec2-grid" style="width:100%">
      <thead><tr><th>Severity</th><th>Alert</th><th>Summary</th><th>Namespace</th><th>State</th><th>Age</th><?php if ($isAdmin): ?><th>Action</th><?php endif; ?></tr></thead>
      <tbody>
      <?php
        // critical first, then warning, then the rest
        usort($am_alerts, function ($a, $b) {
            $ord = ['critical' => 0, 'emergency' => 0, 'warning' => 1, 'info' => 2, 'none' => 3];
            $sa = $ord[strtolower($a['labels']['severity'] ?? '')] ?? 2;
            $sb = $ord[strtolower($b['labels']['severity'] ?? '')] ?? 2;
            return $sa <=> $sb;
        });
        foreach ($am_alerts as $al):
            $sev   = $al['labels']['severity'] ?? 'none';
            $aname = $al['labels']['alertname'] ?? '(unnamed)';
            $summ  = $al['annotations']['summary'] ?? ($al['annotations']['description'] ?? '');
            $state = $al['status']['state'] ?? '';
            $silenced = !empty($al['status']['silencedBy']);
      ?>
      <tr>
        <td><span class="badge <?= sev_badge($sev) ?>"><?= h($sev) ?></span></td>
        <td><strong><?= h($aname) ?></strong></td>
        <td style="font-size:.8rem;max-width:340px"><?= h($summ) ?></td>
        <td style="font-size:.78rem"><?= h($al['labels']['namespace'] ?? '') ?></td>
        <td><span class="badge <?= $silenced ? 'badge-gray' : ($state === 'active' ? 'badge-orange' : 'badge-blue') ?>"><?= h($silenced ? 'silenced' : $state) ?></span></td>
        <td style="font-size:.78rem;white-space:nowrap"><?= h(ss_ago($al['startsAt'] ?? null)) ?></td>
        <?php if ($isAdmin): ?><td style="white-space:nowrap"><?php if (!$silenced): ?><button class="btn btn-xs btn-ghost" onclick="silence('<?= h($aname) ?>')">silence</button><?php else: ?><span style="font-size:.72rem;color:var(--text-light)">—</span><?php endif; ?></td><?php endif; ?>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endif; ?>
</div>

<!-- ── Native StackSmith alert rules ── -->
<div class="card" style="margin-bottom:1rem">
  <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
    <span>Alert Rules — StackSmith Native (<?= count($rules) ?>)</span>
    <?php if ($isAdmin && $dupCount > 0): ?><button class="btn btn-xs" style="color:var(--red)" onclick="dedupe()"><?= $dupCount ?> duplicate<?= $dupCount === 1 ? '' : 's' ?> — clean up</button><?php endif; ?>
  </div>
  <?php if (!count($rules)): ?>
    <div style="padding:1rem;font-size:.85rem;color:var(--text-secondary)">No alert rules defined yet.</div>
  <?php else: ?>
  <div class="ec2-grid-container">
  <table class="ec2-grid" style="width:100%">
    <thead><tr><th>Name</th><th>Condition</th><th>Threshold</th><th>Target</th><th>Notify</th><th>Cooldown</th><th>Status</th><th>Last Fired</th><?php if ($isAdmin): ?><th>Actions</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($rules as $r): ?>
    <tr data-id="<?= (int) $r['id'] ?>">
      <td><strong><?= h($r['name']) ?></strong></td>
      <td><code style="font-size:.76rem"><?= h($r['condition_type']) ?></code></td>
      <td style="font-size:.8rem"><?= h((string) ($r['threshold'] ?? '')) ?></td>
      <td style="font-size:.78rem"><?= h((string) ($r['target'] ?? '')) ?></td>
      <td style="font-size:.76rem"><?= h((string) ($r['notify_email'] ?? '')) ?><?= $r['notify_sms'] ? ' · ' . h($r['notify_sms']) : '' ?></td>
      <td style="font-size:.8rem"><?= (int) $r['cooldown_mins'] ?>m</td>
      <td><span class="badge <?= $r['is_active'] ? 'badge-green' : 'badge-gray' ?>"><?= $r['is_active'] ? 'active' : 'off' ?></span></td>
      <td style="font-size:.76rem"><?= h($r['last_fired'] ?? 'never') ?></td>
      <?php if ($isAdmin): ?><td style="white-space:nowrap">
        <button class="btn btn-xs btn-ghost" onclick='editRule(<?= json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>edit</button>
        <button class="btn btn-xs btn-ghost" onclick="toggleRule(<?= (int) $r['id'] ?>)"><?= $r['is_active'] ? 'disable' : 'enable' ?></button>
        <button class="btn btn-xs" style="color:var(--red)" onclick="delRule(<?= (int) $r['id'] ?>,'<?= h(addslashes($r['name'])) ?>')">del</button>
      </td><?php endif; ?>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<!-- ── Active silences ── -->
<?php if (count($activeSilences)): ?>
<div class="card" style="margin-bottom:1rem">
  <div class="card-header">Active Silences (<?= count($activeSilences) ?>)</div>
  <div class="ec2-grid-container">
  <table class="ec2-grid" style="width:100%">
    <thead><tr><th>Matchers</th><th>Comment</th><th>By</th><th>Ends</th><?php if ($isAdmin): ?><th>Action</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($activeSilences as $s):
        $mtx = implode(', ', array_map(fn($m) => ($m['name'] ?? '') . '=' . ($m['value'] ?? ''), $s['matchers'] ?? [])); ?>
    <tr>
      <td style="font-size:.8rem"><code><?= h($mtx) ?></code></td>
      <td style="font-size:.8rem"><?= h($s['comment'] ?? '') ?></td>
      <td style="font-size:.78rem"><?= h($s['createdBy'] ?? '') ?></td>
      <td style="font-size:.78rem;white-space:nowrap">in <?= h(ss_ago($s['endsAt'] ?? null) ?: '?') ?></td>
      <?php if ($isAdmin): ?><td><button class="btn btn-xs" style="color:var(--red)" onclick="expireSil('<?= h($s['id'] ?? '') ?>')">expire</button></td><?php endif; ?>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<!-- ── Recent history ── -->
<div class="card">
  <div class="card-header">Alert History (<?= count($history) ?> recent)</div>
  <?php if (!count($history)): ?>
    <div style="padding:1rem;font-size:.85rem;color:var(--text-secondary)">No alert history recorded yet.</div>
  <?php else: ?>
  <div class="ec2-grid-container">
  <table class="ec2-grid" style="width:100%">
    <thead><tr><th>Time</th><th>Severity</th><th>Title</th><th>Message</th><th>Acknowledged</th><?php if ($isAdmin): ?><th></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($history as $hh): ?>
    <tr>
      <td style="font-size:.76rem;white-space:nowrap"><?= h($hh['created_at']) ?></td>
      <td><span class="badge <?= sev_badge($hh['severity']) ?>"><?= h($hh['severity']) ?></span></td>
      <td style="font-size:.82rem"><strong><?= h($hh['title']) ?></strong></td>
      <td style="font-size:.78rem;max-width:340px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= h((string) ($hh['message'] ?? '')) ?></td>
      <td style="font-size:.76rem"><?= $hh['acknowledged_at'] ? (h($hh['ack_user'] ?? '?') . ' · ' . h($hh['acknowledged_at'])) : '<span style="color:var(--text-light)">—</span>' ?></td>
      <?php if ($isAdmin): ?><td><?php if (!$hh['acknowledged_at']): ?><button class="btn btn-xs btn-ghost" onclick="ackHist(<?= (int) $hh['id'] ?>)">ack</button><?php endif; ?></td><?php endif; ?>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<div id="al-msg" style="margin-top:.6rem;font-size:.85rem"></div>
</main>
</div>

<?php if ($isAdmin): ?>
<div id="r-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:1000;align-items:center;justify-content:center" onclick="if(event.target===this)closeRule()">
  <form class="card" style="max-width:460px;width:92%;padding:1.2rem" onsubmit="event.preventDefault();submitRule()">
    <h3 id="r-title" style="margin:0 0 .8rem">New Alert Rule</h3>
    <input type="hidden" id="r-id">
    <label class="al-lbl">Name</label><input id="r-name" class="al-input" style="width:100%;margin-bottom:.5rem">
    <label class="al-lbl">Condition</label>
    <select id="r-ct" class="al-input" style="width:100%;margin-bottom:.5rem">
      <option value="container_down">container_down</option>
      <option value="container_restart">container_restart</option>
      <option value="high_cpu">high_cpu</option>
      <option value="high_memory">high_memory</option>
      <option value="high_disk">high_disk</option>
      <option value="image_vuln">image_vuln</option>
      <option value="cert_expiry">cert_expiry</option>
      <option value="custom">custom</option>
    </select>
    <div style="display:flex;gap:.5rem">
      <div style="flex:1"><label class="al-lbl">Threshold</label><input id="r-thr" class="al-input" style="width:100%;margin-bottom:.5rem" placeholder="e.g. 90"></div>
      <div style="flex:1"><label class="al-lbl">Cooldown (min)</label><input id="r-cd" type="number" min="0" value="15" class="al-input" style="width:100%;margin-bottom:.5rem"></div>
    </div>
    <label class="al-lbl">Target (optional)</label><input id="r-tgt" class="al-input" style="width:100%;margin-bottom:.5rem" placeholder="container / host / image">
    <label class="al-lbl">Notify Email (optional)</label><input id="r-email" type="email" class="al-input" style="width:100%;margin-bottom:.5rem">
    <label class="al-lbl">Notify SMS (optional)</label><input id="r-sms" class="al-input" style="width:100%;margin-bottom:.5rem">
    <div style="display:flex;gap:.5rem;margin-top:.6rem"><button type="submit" class="btn btn-primary btn-sm">Save</button><button type="button" class="btn btn-sm btn-ghost" onclick="closeRule()">Cancel</button></div>
  </form>
</div>
<script>
function P(body){ const f=new URLSearchParams(body); return fetch('alerts.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:f}).then(r=>r.json()); }
function msg(t,e){ const m=document.getElementById('al-msg'); m.textContent=t; m.style.color=e?'var(--red)':'var(--dnas-green)'; }
function closeRule(){ document.getElementById('r-modal').style.display='none'; }
function openRule(){ document.getElementById('r-title').textContent='New Alert Rule'; document.getElementById('r-id').value=''; ['r-name','r-thr','r-tgt','r-email','r-sms'].forEach(i=>document.getElementById(i).value=''); document.getElementById('r-ct').value='container_down'; document.getElementById('r-cd').value='15'; document.getElementById('r-modal').style.display='flex'; }
function editRule(r){ document.getElementById('r-title').textContent='Edit rule #'+r.id; document.getElementById('r-id').value=r.id; document.getElementById('r-name').value=r.name||''; document.getElementById('r-ct').value=r.condition_type; document.getElementById('r-thr').value=r.threshold||''; document.getElementById('r-cd').value=r.cooldown_mins||15; document.getElementById('r-tgt').value=r.target||''; document.getElementById('r-email').value=r.notify_email||''; document.getElementById('r-sms').value=r.notify_sms||''; document.getElementById('r-modal').style.display='flex'; }
function submitRule(){ const id=document.getElementById('r-id').value;
  const body={action:id?'rule-update':'rule-create',id:id,name:document.getElementById('r-name').value,condition_type:document.getElementById('r-ct').value,threshold:document.getElementById('r-thr').value,target:document.getElementById('r-tgt').value,notify_email:document.getElementById('r-email').value,notify_sms:document.getElementById('r-sms').value,cooldown_mins:document.getElementById('r-cd').value};
  P(body).then(r=>{ if(r.error){msg(r.error,true);} else {closeRule(); msg(r.output||'saved'); setTimeout(()=>location.reload(),600);} }); }
function toggleRule(id){ P({action:'rule-toggle',id:id}).then(r=>{ if(r.error)msg(r.error,true); else location.reload(); }); }
function delRule(id,name){ if(!confirm('Delete rule "'+name+'"?')) return; P({action:'rule-delete',id:id}).then(r=>{ if(r.error)msg(r.error,true); else location.reload(); }); }
function dedupe(){ if(!confirm('Remove duplicate alert rules (keeps one of each)?')) return; P({action:'rule-dedupe'}).then(r=>{ if(r.error)msg(r.error,true); else { msg(r.output); setTimeout(()=>location.reload(),700); } }); }
function ackHist(id){ P({action:'history-ack',id:id}).then(r=>{ if(r.error)msg(r.error,true); else location.reload(); }); }
function silence(name){ const h=prompt('Silence "'+name+'" for how many hours?','4'); if(!h) return; P({action:'silence-create',alertname:name,hours:h,comment:'silenced from StackSmith UI'}).then(r=>{ if(r.error)msg(r.error,true); else { msg(r.output); setTimeout(()=>location.reload(),700); } }); }
function expireSil(id){ if(!confirm('Expire this silence now?')) return; P({action:'silence-expire',silence_id:id}).then(r=>{ if(r.error)msg(r.error,true); else { msg(r.output); setTimeout(()=>location.reload(),700); } }); }
</script>
<?php endif; ?>
<style>.al-lbl{font-size:.7rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.03em;display:block;margin-bottom:2px}.al-input{padding:.5rem;border:1px solid var(--border-light);border-radius:6px;font-size:.85rem;background:var(--bg-input,#fff);color:inherit}</style>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

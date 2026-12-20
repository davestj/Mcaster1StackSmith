<?php
declare(strict_types=1);
$page_id = 'heartbeats'; $page_title = 'Heartbeats';

require_once __DIR__ . '/app/inc/config.php';
require_once __DIR__ . '/app/inc/traits.db.class.php';

// ── Inline JSON API (must run BEFORE header.php; per project rule) ──
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    require_once __DIR__ . '/app/inc/auth.php';
    $user = ss_require_auth();
    if (!$user) { echo json_encode(['ok'=>false,'error'=>'auth_required']); return; }

    $action = (string)$_GET['api'];
    try {
        if ($action === 'list') {
            $rows = db_rows("
                SELECT hostname, primary_ip, agent_version, agent_platform,
                       last_seen_at, boot_time,
                       expected_every_sec, miss_warn_sec, miss_crit_sec,
                       is_paused, pause_reason, state, last_alert_state, last_alert_at,
                       TIMESTAMPDIFF(SECOND, last_seen_at, NOW()) AS age_sec
                  FROM host_heartbeats
                 ORDER BY FIELD(state,'crit','warn','unknown','paused','ok'), last_seen_at DESC
            ");
            echo json_encode(['ok'=>true, 'hosts'=>$rows]);
            return;
        }
        if ($action === 'detail' && !empty($_GET['host'])) {
            $hostname = (string)$_GET['host'];
            $h = db_row("SELECT * FROM host_heartbeats WHERE hostname = ?", [$hostname]);
            if (!$h) { echo json_encode(['ok'=>false,'error'=>'not_found']); return; }
            $events = db_rows(
                "SELECT seen_at, sample_load, sample_ram_pct, sample_disk_pct
                   FROM host_heartbeat_events WHERE hostname = ?
               ORDER BY seen_at DESC LIMIT 360",
                [$hostname]
            );
            $actions = db_rows(
                "SELECT created_at, action, from_state, to_state, detail
                   FROM host_heartbeat_actions WHERE hostname = ?
               ORDER BY created_at DESC LIMIT 50",
                [$hostname]
            );
            echo json_encode(['ok'=>true, 'host'=>$h, 'events'=>$events, 'actions'=>$actions]);
            return;
        }
        if ($action === 'pause' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $body = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
            $hostname = (string)($body['hostname'] ?? '');
            $reason   = substr((string)($body['reason'] ?? 'manual pause'), 0, 250);
            if (!$hostname) { echo json_encode(['ok'=>false,'error'=>'hostname_required']); return; }
            db_run(
                "UPDATE host_heartbeats SET is_paused = 1, pause_reason = ?, state = 'paused' WHERE hostname = ?",
                [$reason, $hostname]
            );
            db_run(
                "INSERT INTO host_heartbeat_actions (hostname, action, detail) VALUES (?, 'paused', ?)",
                [$hostname, $reason]
            );
            echo json_encode(['ok'=>true]); return;
        }
        if ($action === 'resume' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $body = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
            $hostname = (string)($body['hostname'] ?? '');
            if (!$hostname) { echo json_encode(['ok'=>false,'error'=>'hostname_required']); return; }
            db_run(
                "UPDATE host_heartbeats SET is_paused = 0, pause_reason = NULL, state = 'unknown' WHERE hostname = ?",
                [$hostname]
            );
            db_run(
                "INSERT INTO host_heartbeat_actions (hostname, action) VALUES (?, 'resumed')",
                [$hostname]
            );
            echo json_encode(['ok'=>true]); return;
        }
        if ($action === 'set_thresholds' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $body = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
            $hostname = (string)($body['hostname'] ?? '');
            $warn = (int)($body['miss_warn_sec'] ?? 180);
            $crit = (int)($body['miss_crit_sec'] ?? 600);
            if (!$hostname) { echo json_encode(['ok'=>false,'error'=>'hostname_required']); return; }
            $warn = max(30, min(86400, $warn));
            $crit = max($warn + 30, min(86400, $crit));
            db_run(
                "UPDATE host_heartbeats SET miss_warn_sec = ?, miss_crit_sec = ? WHERE hostname = ?",
                [$warn, $crit, $hostname]
            );
            echo json_encode(['ok'=>true, 'miss_warn_sec'=>$warn, 'miss_crit_sec'=>$crit]); return;
        }
        if ($action === 'forget' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $body = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
            $hostname = (string)($body['hostname'] ?? '');
            if (!$hostname) { echo json_encode(['ok'=>false,'error'=>'hostname_required']); return; }
            db_run("DELETE FROM host_heartbeats WHERE hostname = ?", [$hostname]);
            echo json_encode(['ok'=>true]); return;
        }
        echo json_encode(['ok'=>false,'error'=>'unknown_action']);
        return;
    } catch (\Throwable $e) {
        echo json_encode(['ok'=>false,'error'=>'exception','detail'=>$e->getMessage()]);
        return;
    }
}

// ── Page render ──
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-observability.php'; ?>
<main class="ec2-main" style="padding:1rem">

<div class="page-header">
    <h1>MC1Watch Heartbeats</h1>
    <p>Every fleet host phones home. If one stops, both <code>dstjohn@mcaster1.local</code>
       and <code>dstjohn@mcaster1.net</code> get a heads-up within minutes.</p>
</div>

<div class="grid-4" style="margin-bottom:1rem">
    <div class="stat-card"><div class="stat-value" id="cnt-ok">--</div><div class="stat-label">OK</div></div>
    <div class="stat-card"><div class="stat-value" id="cnt-warn" style="color:#d97706">--</div><div class="stat-label">Warn</div></div>
    <div class="stat-card"><div class="stat-value" id="cnt-crit" style="color:#b91c1c">--</div><div class="stat-label">Crit</div></div>
    <div class="stat-card"><div class="stat-value" id="cnt-paused">--</div><div class="stat-label">Paused / Unknown</div></div>
</div>

<div class="card">
    <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
        <span>Hosts</span>
        <span style="font-size:.78rem;color:var(--text-secondary)">
            Auto-refresh every 15s · <span id="last-refresh">—</span>
        </span>
    </div>
    <div style="overflow-x:auto">
    <table style="width:100%;border-collapse:collapse">
        <thead>
            <tr style="background:var(--bg);text-align:left">
                <th style="padding:.5rem">Host</th>
                <th style="padding:.5rem">State</th>
                <th style="padding:.5rem">IP</th>
                <th style="padding:.5rem">Last seen</th>
                <th style="padding:.5rem">Cadence</th>
                <th style="padding:.5rem">Thresholds</th>
                <th style="padding:.5rem">Agent</th>
                <th style="padding:.5rem">Actions</th>
            </tr>
        </thead>
        <tbody id="hb-tbody"><tr><td colspan="8" style="padding:1rem;color:var(--text-secondary)">Loading…</td></tr></tbody>
    </table>
    </div>
</div>

</main>
</div>

<style>
.hb-pill { display:inline-block; padding: 2px 9px; border-radius: 999px; font-size: .76rem; font-weight: 600; }
.hb-ok    { background:#16a34a; color:#fff; }
.hb-warn  { background:#d97706; color:#fff; }
.hb-crit  { background:#b91c1c; color:#fff; }
.hb-paused{ background:#6b7280; color:#fff; }
.hb-unknown{ background:#374151; color:#fff; }
.hb-row td { padding: .5rem; border-top: 1px solid var(--border); font-size:.88rem; }
.hb-row button { font:inherit; padding:.25rem .5rem; cursor:pointer; background:var(--surface); color:var(--text); border:1px solid var(--border); border-radius:4px; margin-right:4px; }
.hb-row button.danger { background:#b91c1c; color:#fff; border-color:#b91c1c; }
.hb-row .age-fresh { color: var(--text-secondary); }
.hb-row .age-stale { color: #b91c1c; font-weight:600; }
</style>

<script>
(function () {
    function escapeHtml(s) { return (s||'').toString().replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
    function fmtAge(sec) {
        sec = Math.max(0, Math.floor(sec || 0));
        if (sec < 60) return sec + 's';
        if (sec < 3600) return Math.floor(sec/60) + 'm';
        if (sec < 86400) return Math.floor(sec/3600) + 'h ' + Math.floor((sec%3600)/60) + 'm';
        return Math.floor(sec/86400) + 'd ' + Math.floor((sec%86400)/3600) + 'h';
    }
    async function api(method, path, body) {
        const opts = { method, credentials: 'same-origin', headers: { 'Accept':'application/json' } };
        if (body !== undefined) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
        const r = await fetch(path, opts);
        return await r.json();
    }
    async function reload() {
        const j = await api('GET', '/heartbeats.php?api=list');
        if (!j.ok) { document.getElementById('hb-tbody').innerHTML = '<tr><td colspan="8" style="color:#b91c1c">' + escapeHtml(j.error) + '</td></tr>'; return; }
        const hosts = j.hosts || [];
        let ok=0, warn=0, crit=0, paused=0;
        const rows = hosts.map(h => {
            if (h.state === 'ok') ok++;
            else if (h.state === 'warn') warn++;
            else if (h.state === 'crit') crit++;
            else paused++;
            const ageSec = parseInt(h.age_sec || 0, 10);
            const ageCls = ageSec > h.miss_warn_sec ? 'age-stale' : 'age-fresh';
            return `
              <tr class="hb-row">
                <td><strong>${escapeHtml(h.hostname)}</strong>${h.pause_reason ? '<br><span style="font-size:.75rem;color:var(--text-secondary)">' + escapeHtml(h.pause_reason) + '</span>' : ''}</td>
                <td><span class="hb-pill hb-${escapeHtml(h.state||'unknown')}">${escapeHtml((h.state||'unknown').toUpperCase())}</span></td>
                <td><code>${escapeHtml(h.primary_ip||'—')}</code></td>
                <td><span class="${ageCls}">${escapeHtml(h.last_seen_at||'never')}<br>${fmtAge(ageSec)} ago</span></td>
                <td>${escapeHtml(h.expected_every_sec)}s</td>
                <td>warn ${escapeHtml(h.miss_warn_sec)}s · crit ${escapeHtml(h.miss_crit_sec)}s</td>
                <td><span style="font-size:.78rem;color:var(--text-secondary)">${escapeHtml(h.agent_version||'?')} (${escapeHtml(h.agent_platform||'?')})</span></td>
                <td>
                  ${h.is_paused == 1
                      ? `<button data-act="resume" data-host="${escapeHtml(h.hostname)}">Resume</button>`
                      : `<button data-act="pause" data-host="${escapeHtml(h.hostname)}">Pause</button>`}
                  <button data-act="thresh" data-host="${escapeHtml(h.hostname)}" data-warn="${h.miss_warn_sec}" data-crit="${h.miss_crit_sec}">Thresholds</button>
                  <button data-act="forget" data-host="${escapeHtml(h.hostname)}" class="danger">Forget</button>
                </td>
              </tr>`;
        }).join('');
        document.getElementById('hb-tbody').innerHTML = rows || '<tr><td colspan="8" style="padding:1rem;color:var(--text-secondary)">No heartbeats received yet. Configure agents to phone home at /opt/stacksmith/etc/heartbeat.conf</td></tr>';
        document.getElementById('cnt-ok').textContent = ok;
        document.getElementById('cnt-warn').textContent = warn;
        document.getElementById('cnt-crit').textContent = crit;
        document.getElementById('cnt-paused').textContent = paused;
        document.getElementById('last-refresh').textContent = new Date().toLocaleTimeString();
    }
    document.addEventListener('click', async (e) => {
        const btn = e.target.closest('button[data-act]');
        if (!btn) return;
        const host = btn.dataset.host;
        const act  = btn.dataset.act;
        if (act === 'pause') {
            const reason = prompt(`Pause heartbeat alerts for ${host}? Reason:`, 'manual maintenance');
            if (!reason) return;
            await api('POST', '/heartbeats.php?api=pause', { hostname: host, reason });
        } else if (act === 'resume') {
            await api('POST', '/heartbeats.php?api=resume', { hostname: host });
        } else if (act === 'thresh') {
            const w = parseInt(prompt(`Warn after how many seconds silent? (${host})`, btn.dataset.warn), 10);
            if (!w) return;
            const c = parseInt(prompt(`Crit after how many seconds silent? (${host})`, btn.dataset.crit), 10);
            if (!c) return;
            await api('POST', '/heartbeats.php?api=set_thresholds', { hostname: host, miss_warn_sec: w, miss_crit_sec: c });
        } else if (act === 'forget') {
            if (!confirm(`Forget ${host}? It'll re-appear on the next heartbeat.`)) return;
            await api('POST', '/heartbeats.php?api=forget', { hostname: host });
        }
        reload();
    });
    reload();
    setInterval(reload, 15000);
})();
</script>

<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

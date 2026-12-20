<?php
declare(strict_types=1);
$page_id = 'security-groups'; $page_title = 'Security Groups';

require_once __DIR__ . '/app/inc/config.php';
require_once __DIR__ . '/app/inc/traits.db.class.php';
require_once __DIR__ . '/app/inc/cloud-agent.php';
require_once __DIR__ . '/app/inc/firewall-render.php';
require_once __DIR__ . '/app/inc/infra-hosts.php';

// ── Inline JSON API (must run BEFORE header.php) ──
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    require_once __DIR__ . '/app/inc/auth.php';
    $user = ss_require_auth();
    if (!$user) { echo json_encode(['ok'=>false,'error'=>'auth_required']); return; }

    $action = (string)$_GET['api'];
    $body   = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];

    try {
        switch ($action) {
        case 'list':
            $groups = db_rows("
                SELECT sg.id, sg.name, sg.slug, sg.description, sg.scope, sg.is_default, sg.is_active,
                       (SELECT COUNT(*) FROM security_group_rules r WHERE r.security_group_id = sg.id) AS rule_count,
                       (SELECT COUNT(*) FROM security_group_assignments a WHERE a.sg_id = sg.id) AS assigned_count
                  FROM security_groups sg ORDER BY sg.id");
            $subnets = db_rows("SELECT id, cidr, label, is_active FROM trusted_subnets ORDER BY id");
            echo json_encode(['ok'=>true, 'groups'=>$groups, 'subnets'=>$subnets]);
            return;

        case 'rules':
            $sgId = (int)($_GET['sg_id'] ?? 0);
            $rules = db_rows("
                SELECT id, protocol, port_from, port_to, cidr, description, direction
                  FROM security_group_rules WHERE security_group_id = ? ORDER BY id", [$sgId]);
            echo json_encode(['ok'=>true, 'rules'=>$rules]); return;

        case 'assigned_to_host':
            $host = (string)($_GET['host'] ?? '');
            $rows = db_rows("
                SELECT a.id, a.sg_id, sg.slug, sg.name, a.backend, a.apply_state, a.applied_at,
                       LEFT(COALESCE(a.apply_detail,''),200) AS apply_detail
                  FROM security_group_assignments a
                  JOIN security_groups sg ON sg.id=a.sg_id
                 WHERE a.hostname = ? ORDER BY sg.slug", [$host]);
            echo json_encode(['ok'=>true, 'host'=>$host, 'assignments'=>$rows]); return;

        case 'render_preview':
            $host    = (string)($body['hostname'] ?? '');
            $backend = (string)($body['backend']  ?? 'ufw');
            if (!$host) { echo json_encode(['ok'=>false,'error'=>'hostname_required']); return; }
            $r = ss_render_firewall_script($host, $backend);
            echo json_encode(['ok'=>true] + $r); return;

        case 'assign':
            $host = (string)($body['hostname'] ?? '');
            $sgId = (int)($body['sg_id'] ?? 0);
            $bk   = (string)($body['backend'] ?? 'ufw');
            if (!$host || !$sgId) { echo json_encode(['ok'=>false,'error'=>'host+sg_id required']); return; }
            db_run("INSERT IGNORE INTO security_group_assignments (sg_id, hostname, backend, apply_state) VALUES (?, ?, ?, 'pending')",
                   [$sgId, $host, $bk]);
            echo json_encode(['ok'=>true]); return;

        case 'unassign':
            $host = (string)($body['hostname'] ?? '');
            $sgId = (int)($body['sg_id'] ?? 0);
            if (!$host || !$sgId) { echo json_encode(['ok'=>false,'error'=>'host+sg_id required']); return; }
            db_run("DELETE FROM security_group_assignments WHERE hostname=? AND sg_id=?", [$host, $sgId]);
            echo json_encode(['ok'=>true]); return;

        case 'apply':
            $host    = (string)($body['hostname'] ?? '');
            $backend = (string)($body['backend']  ?? 'ufw');
            $dryRun  = (bool)($body['dry_run'] ?? false);
            if (!$host) { echo json_encode(['ok'=>false,'error'=>'hostname_required']); return; }

            // Render
            $r = ss_render_firewall_script($host, $backend);
            $script = $r['script']; $sha = $r['sha256'];

            // Find host's agent endpoint from infrastructure_hosts
            $h = db_row("SELECT ip, agent_port FROM infrastructure_hosts WHERE name = ? AND is_active = 1", [$host]);
            if (!$h) { echo json_encode(['ok'=>false,'error'=>'host_not_in_inventory']); return; }
            $agent = $h['ip'] . ':' . ($h['agent_port'] ?: 9590);

            $resp = cloudAgent($agent, '/firewall/apply', 'POST', [
                'backend' => $backend, 'script' => $script, 'sha256' => $sha, 'dry_run' => $dryRun,
            ]);

            $applyState = ($resp && !empty($resp['ok'])) ? 'applied' : 'failed';
            $detail = $resp ? json_encode($resp) : 'agent_unreachable';
            db_run(
                "UPDATE security_group_assignments
                    SET apply_state = ?, applied_at = NOW(), apply_detail = ?
                  WHERE hostname = ?",
                [$applyState, $detail, $host]
            );
            echo json_encode(['ok' => $applyState === 'applied', 'host' => $host,
                              'backend' => $backend, 'sha256' => $sha,
                              'dry_run' => $dryRun, 'agent' => $resp]);
            return;

        case 'state':
            $host = (string)($_GET['host'] ?? '');
            $h = db_row("SELECT ip, agent_port FROM infrastructure_hosts WHERE name = ? AND is_active = 1", [$host]);
            if (!$h) { echo json_encode(['ok'=>false,'error'=>'host_not_in_inventory']); return; }
            $agent = $h['ip'] . ':' . ($h['agent_port'] ?: 9590);
            $resp  = cloudAgent($agent, '/firewall/state', 'GET');
            echo json_encode(['ok'=>true, 'host'=>$host, 'state'=>$resp]); return;

        case 'subnet_add':
            $cidr  = trim((string)($body['cidr'] ?? ''));
            $label = trim((string)($body['label'] ?? ''));
            if (!$cidr) { echo json_encode(['ok'=>false,'error'=>'cidr_required']); return; }
            db_run("INSERT INTO trusted_subnets (cidr, label, added_by) VALUES (?, ?, 'ui')
                    ON DUPLICATE KEY UPDATE label = VALUES(label), is_active = 1",
                   [$cidr, $label]);
            echo json_encode(['ok'=>true]); return;

        case 'subnet_remove':
            $id = (int)($body['id'] ?? 0);
            if (!$id) { echo json_encode(['ok'=>false,'error'=>'id_required']); return; }
            db_run("UPDATE trusted_subnets SET is_active = 0 WHERE id = ?", [$id]);
            echo json_encode(['ok'=>true]); return;

        default:
            echo json_encode(['ok'=>false,'error'=>'unknown_action']); return;
        }
    } catch (\Throwable $e) {
        echo json_encode(['ok'=>false,'error'=>'exception','detail'=>$e->getMessage()]); return;
    }
}

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-security.php'; ?>
<main class="ec2-main" style="padding:1rem">

<div class="page-header">
    <h1>Security Groups</h1>
    <p>Reusable firewall rule bundles. Assign to a host → agent renders a UFW or iptables script and applies it.</p>
</div>

<div class="grid-3" style="margin-bottom:1rem">
    <div class="stat-card"><div class="stat-value" id="sg-count">--</div><div class="stat-label">Groups</div></div>
    <div class="stat-card"><div class="stat-value" id="sg-rules">--</div><div class="stat-label">Rules</div></div>
    <div class="stat-card"><div class="stat-value" id="sg-subnets">--</div><div class="stat-label">Trusted CIDRs</div></div>
</div>

<div class="card" style="margin-bottom:1rem">
    <div class="card-header">Trusted Subnets (expands the <code>__SUBNETS_ENV__</code> placeholder in admin-trusted)</div>
    <div style="padding:.6rem;display:flex;gap:.4rem;flex-wrap:wrap" id="subnets-bar"></div>
    <div style="padding:.4rem .6rem .6rem;display:flex;gap:.5rem">
        <input id="new-cidr" placeholder="CIDR e.g. 192.0.2.4/30" style="flex:0 0 220px">
        <input id="new-label" placeholder="label (optional)" style="flex:1">
        <button id="add-cidr">Add</button>
    </div>
</div>

<div class="card">
    <div class="card-header">Groups</div>
    <table style="width:100%;border-collapse:collapse">
        <thead><tr style="background:var(--bg)"><th style="padding:.5rem;text-align:left">Slug</th><th>Scope</th><th>Rules</th><th>Hosts</th><th>Default?</th><th></th></tr></thead>
        <tbody id="groups-tbody"></tbody>
    </table>
</div>

<div class="card" style="margin-top:1rem">
    <div class="card-header">Apply to Host</div>
    <div style="padding:.6rem;display:grid;grid-template-columns:1fr 200px 200px 1fr;gap:.5rem;align-items:center">
        <select id="apply-host"></select>
        <select id="apply-backend"><option>ufw</option><option>iptables</option></select>
        <label style="font-size:.85rem"><input type="checkbox" id="apply-dryrun"> dry-run (lint only)</label>
        <div>
            <button id="apply-preview">Preview</button>
            <button id="apply-go" class="primary">Apply now</button>
        </div>
    </div>
    <pre id="apply-output" style="margin:0;padding:.7rem;background:var(--bg);max-height:400px;overflow:auto;font:12px ui-monospace,Menlo,monospace;border-top:1px solid var(--border);white-space:pre-wrap"></pre>
</div>

</main>
</div>

<style>
.sg-pill { display:inline-block;padding:1px 7px;border-radius:999px;font-size:.72rem;font-weight:600;background:var(--accent);color:#fff;margin-right:4px }
.sg-pill.scope-public { background:#0891b2 }
.sg-pill.scope-homelab { background:#7c3aed }
.sg-pill.def { background:#16a34a }
#groups-tbody td { padding:.45rem;border-top:1px solid var(--border);font-size:.88rem }
#groups-tbody button { padding:.22rem .55rem;font:inherit;cursor:pointer;background:var(--surface);color:var(--text);border:1px solid var(--border);border-radius:4px }
#subnets-bar .cidr-pill { background:var(--surface);border:1px solid var(--border);padding:.25rem .55rem;border-radius:999px;font-size:.78rem }
#subnets-bar .cidr-pill button { background:none;border:0;color:#b91c1c;cursor:pointer;font-size:.9rem;padding:0 0 0 .35rem }
input, select { padding:.4rem .55rem;font:inherit;background:var(--bg);color:var(--text);border:1px solid var(--border);border-radius:4px }
button.primary { background:var(--accent);color:#fff;border-color:var(--accent) }
</style>

<script>
(function () {
    function escapeHtml(s) { return (s||'').toString().replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
    async function api(method, path, body) {
        const opts = { method, credentials:'same-origin', headers: { 'Accept':'application/json' } };
        if (body !== undefined) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
        const r = await fetch(path, opts);
        return r.json();
    }
    let _hosts = [];

    async function loadHosts() {
        const r = await fetch('/cloud-monitoring.php?api=hosts', { credentials:'same-origin' });
        if (r.ok) { try { const j = await r.json(); _hosts = j.hosts || []; } catch (_) {} }
        if (!_hosts.length) {
            // Fallback: pull from infra-hosts via security-groups assignments meta
            _hosts = [{name:'ovh-us-east-va-2'}, {name:'ovh-us-west-or-2'}, {name:'mc1desktop'}, {name:'ovh-us-east'}, {name:'ovh-us-west'}];
        }
        const sel = document.getElementById('apply-host');
        sel.innerHTML = _hosts.map(h => `<option value="${escapeHtml(h.name)}">${escapeHtml(h.name)}</option>`).join('');
    }

    async function reload() {
        const j = await api('GET', '/security-groups.php?api=list');
        if (!j.ok) return;
        document.getElementById('sg-count').textContent = j.groups.length;
        document.getElementById('sg-rules').textContent = j.groups.reduce((a,g)=>a+(parseInt(g.rule_count,10)||0),0);
        document.getElementById('sg-subnets').textContent = j.subnets.filter(s=>s.is_active==1).length;
        document.getElementById('groups-tbody').innerHTML = j.groups.map(g => `
          <tr>
            <td><strong>${escapeHtml(g.slug || g.name)}</strong><br><span style="color:var(--text-secondary);font-size:.78rem">${escapeHtml(g.description||'')}</span></td>
            <td><span class="sg-pill scope-${escapeHtml(g.scope||'any')}">${escapeHtml(g.scope||'any')}</span></td>
            <td>${escapeHtml(g.rule_count)}</td>
            <td>${escapeHtml(g.assigned_count)}</td>
            <td>${g.is_default == 1 ? '<span class="sg-pill def">default</span>' : ''}</td>
            <td><button data-act="show-rules" data-id="${g.id}">Rules</button></td>
          </tr>`).join('');
        document.getElementById('subnets-bar').innerHTML = j.subnets.filter(s=>s.is_active==1).map(s => `
          <span class="cidr-pill"><code>${escapeHtml(s.cidr)}</code> ${escapeHtml(s.label||'')}<button data-act="rm-subnet" data-id="${s.id}">×</button></span>
        `).join('');
    }

    document.addEventListener('click', async e => {
        const btn = e.target.closest('button[data-act]');
        if (!btn) return;
        if (btn.dataset.act === 'show-rules') {
            const j = await api('GET', '/security-groups.php?api=rules&sg_id=' + btn.dataset.id);
            if (j.ok) {
                alert((j.rules||[]).map(r =>
                    `${r.protocol} ${r.port_from || '-'}${r.port_to && r.port_to != r.port_from ? '-'+r.port_to : ''} from ${r.cidr}  // ${r.description||''}`
                ).join('\n') || '(no rules)');
            }
        } else if (btn.dataset.act === 'rm-subnet') {
            if (!confirm('Remove subnet?')) return;
            await api('POST', '/security-groups.php?api=subnet_remove', { id: parseInt(btn.dataset.id, 10) });
            reload();
        }
    });

    document.getElementById('add-cidr').addEventListener('click', async () => {
        const cidr = document.getElementById('new-cidr').value.trim();
        const label = document.getElementById('new-label').value.trim();
        if (!cidr) return;
        await api('POST', '/security-groups.php?api=subnet_add', { cidr, label });
        document.getElementById('new-cidr').value = '';
        document.getElementById('new-label').value = '';
        reload();
    });

    document.getElementById('apply-preview').addEventListener('click', async () => {
        const host = document.getElementById('apply-host').value;
        const backend = document.getElementById('apply-backend').value;
        const out = document.getElementById('apply-output');
        out.textContent = 'Rendering…';
        const j = await api('POST', '/security-groups.php?api=render_preview', { hostname: host, backend });
        if (!j.ok) { out.textContent = 'ERROR: ' + (j.error || 'unknown'); return; }
        out.textContent = `# host: ${host}  backend: ${backend}  sha256: ${j.sha256}  rules: ${j.rule_count}\n\n` + j.script;
    });
    document.getElementById('apply-go').addEventListener('click', async () => {
        const host = document.getElementById('apply-host').value;
        const backend = document.getElementById('apply-backend').value;
        const dry = document.getElementById('apply-dryrun').checked;
        const out = document.getElementById('apply-output');
        if (!confirm(`Apply ${backend} ruleset to ${host}${dry?' (dry-run)':''}?`)) return;
        out.textContent = 'Applying…';
        const j = await api('POST', '/security-groups.php?api=apply', { hostname: host, backend, dry_run: dry });
        out.textContent = JSON.stringify(j, null, 2);
        reload();
    });

    loadHosts();
    reload();
})();
</script>

<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

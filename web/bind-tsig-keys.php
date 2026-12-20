<?php
/**
 * BIND9 TSIG Keys — list, create, rotate.
 *
 * Phase 4 wiring will populate this. Currently a scaffold that lists the
 * single existing key (mcaster1-xfr) by name only — the key MATERIAL is
 * never echoed to the page or logs.
 *
 * Per the task hard rules, rotation is offered but disabled by default
 * with a confirmation flow because it requires a coordinated push to
 * every secondary that references the key.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND TSIG Keys';

require_once __DIR__ . '/app/inc/bind-shared.php';

/**
 * tsig_rot_log — append a row to dns_tsig_rotation_log. Strips key body
 * fields out of $detail before persisting per the never-log-key-bytes rule.
 * Returns the inserted row id (0 on failure — failure is non-fatal so a DB
 * outage doesn't block the rotation).
 */
function tsig_rot_log(string $key_name, ?int $userId, string $status, string $step, array $detail, int $zones = 0, int $secs = 0, int $ok = 0, int $failed = 0): int {
    // Strip any key-body fields that might have leaked into detail.
    foreach (['new_key_body', 'body', 'secret', 'key', 'key_body'] as $bad) {
        if (isset($detail[$bad])) $detail[$bad] = '[REDACTED]';
    }
    try {
        db_run(
            'INSERT INTO dns_tsig_rotation_log
              (key_name, actor_user_id, status, step, detail_json,
               zones_count, secondaries_count, secondaries_ok, secondaries_failed,
               finished_at)
             VALUES
              (:k, :u, :s, :st, :j, :z, :sc, :ok, :fl, :ft)',
            [
                ':k'  => $key_name,
                ':u'  => $userId,
                ':s'  => $status,
                ':st' => $step,
                ':j'  => json_encode($detail, JSON_UNESCAPED_SLASHES),
                ':z'  => $zones,
                ':sc' => $secs,
                ':ok' => $ok,
                ':fl' => $failed,
                ':ft' => in_array($status, ['succeeded','failed','rolled_back'], true)
                    ? date('Y-m-d H:i:s') : null,
            ]
        );
        return db_last_id();
    } catch (\Throwable $e) {
        // DB outage during rotate — surface in error_log only.
        error_log('tsig_rot_log insert failed: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Map of secondary BIND servers we know about. Each entry is a key into the
 * cloud-agent.php $servers map. The rotation flow pushes the new key body
 * to each via /dns/tsig/install-key. Add a server here only after wiring it
 * in cloud-agent.php — bind_agent($path, $method, $body, $server).
 */
const TSIG_ROTATE_SECONDARIES = ['us-east'];

bind_handle_ajax([
    'list' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/tsig/list');
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    'create_key' => function (array $p, array $u): array {
        $name = trim((string)($p['name'] ?? ''));
        $algo = strtolower(trim((string)($p['algorithm'] ?? 'hmac-sha256')));
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) {
            return ['ok' => false, 'error' => 'invalid key name (letters/digits/_/- up to 64 chars)'];
        }
        if (!in_array($algo, ['hmac-sha256','hmac-sha384','hmac-sha512','hmac-sha1','hmac-md5'], true)) {
            return ['ok' => false, 'error' => 'unsupported algorithm'];
        }
        $resp = bind_agent('/dns/tsig/create', 'POST', ['name' => $name, 'algorithm' => $algo]);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        // Agent returns name/algorithm/file — never the key bytes.
        return ['ok' => true, 'data' => $resp];
    },
    /**
     * Step 1: enumerate zones + secondary IPs that reference the key. The
     * UI uses this to render the confirm dialog before any state change.
     */
    'rotate_preview' => function (array $p, array $u): array {
        $name = trim((string)($p['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) {
            return ['ok' => false, 'error' => 'invalid key name'];
        }
        $resp = bind_agent('/dns/tsig/usage?name=' . urlencode($name));
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return [
            'ok'   => true,
            'data' => [
                'name'        => $name,
                'zones'       => array_values((array)($resp['zones']       ?? [])),
                'secondaries' => array_values((array)($resp['secondaries'] ?? [])),
                'rotate_targets' => TSIG_ROTATE_SECONDARIES,
            ],
        ];
    },
    /**
     * Step 2: rotate. The agent does the local atomic swap and returns the
     * new key body. We then fan out to each secondary's /dns/tsig/install-key
     * endpoint via bind_agent($..., $server) — never echoing the body back
     * to the client.
     *
     * Audit rows land at every step; the body is stripped before insert.
     */
    'rotate_commit' => function (array $p, array $u): array {
        $name = trim((string)($p['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) {
            return ['ok' => false, 'error' => 'invalid key name'];
        }
        $confirm = (string)($p['confirm'] ?? '');
        if ($confirm !== $name) {
            return ['ok' => false, 'error' => 'confirmation token must match key name exactly'];
        }
        $userId = (int)($u['id'] ?? 0) ?: null;
        tsig_rot_log($name, $userId, 'started', 'init', ['note' => 'rotation requested']);

        // Phase A — local rotate on PRIMARY.
        $rot = bind_agent('/dns/tsig/rotate?name=' . urlencode($name), 'POST', []);
        if (!is_array($rot) || empty($rot['ok'])) {
            $err = is_array($rot) ? (string)($rot['error'] ?? 'rotate failed') : 'agent unreachable';
            tsig_rot_log($name, $userId, 'failed', 'rotate_primary', ['error' => $err]);
            return ['ok' => false, 'error' => $err];
        }
        $body = (string)($rot['new_key_body'] ?? '');
        $zones = (array)($rot['zones_affected'] ?? []);
        $secsFromAgent = (array)($rot['secondaries']  ?? []);
        $bakPath = (string)($rot['backup_path']    ?? '');

        if ($body === '') {
            tsig_rot_log($name, $userId, 'failed', 'rotate_primary',
                ['error' => 'agent returned empty body', 'backup' => $bakPath]);
            return ['ok' => false, 'error' => 'agent returned empty key body'];
        }
        // Audit the local-side success — but NEVER the body. Length only.
        tsig_rot_log($name, $userId, 'started', 'rotate_primary_ok',
            ['backup' => $bakPath, 'body_len' => strlen($body),
             'zones' => $zones, 'secondaries' => $secsFromAgent],
            count($zones), count($secsFromAgent));

        // Phase B — fan out to each known secondary agent.
        $okList = [];
        $failList = [];
        foreach (TSIG_ROTATE_SECONDARIES as $server) {
            $resp = bind_agent('/dns/tsig/install-key', 'POST',
                ['name' => $name, 'body' => $body], $server);
            if (is_array($resp) && !empty($resp['ok'])) {
                $okList[] = $server;
                tsig_rot_log($name, $userId, 'started', 'install_secondary',
                    ['server' => $server, 'installed_bytes' => (int)($resp['installed_bytes'] ?? 0)]);
            } else {
                $err = is_array($resp) ? (string)($resp['error'] ?? 'install failed') : 'agent unreachable';
                $failList[] = ['server' => $server, 'error' => $err];
                tsig_rot_log($name, $userId, 'failed', 'install_secondary',
                    ['server' => $server, 'error' => $err]);
            }
        }
        // Body has done its job — drop the local reference. PHP can't truly
        // erase a string but we at least don't keep it in scope longer than
        // necessary.
        $body = '';
        unset($body);

        $finalStatus = empty($failList) ? 'succeeded' : 'failed';
        tsig_rot_log($name, $userId, $finalStatus, 'finalize',
            ['ok' => $okList, 'failed' => $failList, 'backup' => $bakPath],
            count($zones), count(TSIG_ROTATE_SECONDARIES),
            count($okList), count($failList));

        return [
            'ok'              => empty($failList),
            'data'            => [
                'name'         => $name,
                'zones'        => $zones,
                'pushed_ok'    => $okList,
                'pushed_failed'=> $failList,
                'backup'       => $bakPath,
                'note'         => 'Old key archived. To clean: remove ' . $bakPath . ' after 24h.',
            ],
            'error' => empty($failList) ? null : 'one or more secondaries failed; see pushed_failed',
        ];
    },
    /**
     * Step 3: history view for the audit log on a per-key basis. Read-only.
     */
    'rotate_history' => function (array $p, array $u): array {
        $name = trim((string)($p['name'] ?? ''));
        if ($name !== '' && !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) {
            return ['ok' => false, 'error' => 'invalid key name'];
        }
        try {
            $rows = $name === ''
                ? db_rows('SELECT id, key_name, status, step, started_at, finished_at,
                                  zones_count, secondaries_count, secondaries_ok, secondaries_failed
                          FROM dns_tsig_rotation_log
                          ORDER BY id DESC LIMIT 50')
                : db_rows('SELECT id, key_name, status, step, started_at, finished_at,
                                  zones_count, secondaries_count, secondaries_ok, secondaries_failed
                          FROM dns_tsig_rotation_log
                          WHERE key_name = :k
                          ORDER BY id DESC LIMIT 50',
                          [':k' => $name]);
            return ['ok' => true, 'data' => ['rows' => $rows]];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'history lookup failed: ' . $e->getMessage()];
        }
    },
]);

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1200px;margin:0 auto">

<?php bind_page_header(
    'TSIG Keys',
    'Transfer-signature keys used to gate AXFR between ns0 and ns1. Key contents are never displayed on this page.',
    $icons['tsig']
); ?>

<?php bind_phase_card(4,
    'List, create, and rotate TSIG keys. Key bytes never leave the server. Rotate requires confirmation + coordinated secondary push.',
    ['/api/dns/v1/bind/tsig/list (GET)', '/api/dns/v1/bind/tsig/create (POST)', '/api/dns/v1/bind/tsig/rotate (POST)']
); ?>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Create new TSIG key</span></div>
  <div style="padding:1rem;font-size:.85rem;display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
    <label style="flex:1;min-width:220px">Name <input id="new-tsig-name" type="text" class="ec2-input" pattern="[A-Za-z0-9_\-]{1,64}" placeholder="e.g. ns1-xfr"></label>
    <label>Algorithm
      <select id="new-tsig-algo" class="ec2-input">
        <option value="hmac-sha256">hmac-sha256</option>
        <option value="hmac-sha384">hmac-sha384</option>
        <option value="hmac-sha512">hmac-sha512</option>
        <option value="hmac-sha1">hmac-sha1</option>
      </select>
    </label>
    <button id="btn-create-tsig" class="ec2-btn ec2-btn-primary" onclick="createKey()">Generate key</button>
  </div>
  <div style="padding:0 1rem 1rem;font-size:.78rem;color:var(--text-secondary)">Key bytes are written to <code>/etc/bind/&lt;name&gt;.key</code> with mode 0640 root:bind. Bytes never leave the server.</div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Keys</span><button class="ec2-btn ec2-btn-sm" onclick="loadKeys()">Refresh</button></div>
  <div id="keys-table" style="padding:.75rem">
    <p class="ec2-loading">Loading keys...</p>
  </div>
</div>

<div class="card">
  <div class="card-header"><span>Rotation history</span><button class="ec2-btn ec2-btn-sm" onclick="loadHistory()">Refresh</button></div>
  <div id="rotation-history" style="padding:.75rem">
    <p class="ec2-loading">Loading history...</p>
  </div>
</div>

</main>

<script>
async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false,error:e.message}; }
}
function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

async function loadKeys(){
    const r = await dnsPost('list');
    if (!r || !r.ok){
        document.getElementById('keys-table').innerHTML =
            '<p class="ec2-empty" style="color:#dc2626">' + esc((r && r.error) || 'load failed') + '</p>';
        return;
    }
    const data = r.data || {};
    const keys = data.keys || [];
    if (!keys.length){
        document.getElementById('keys-table').innerHTML = '<p class="ec2-empty">No TSIG keys found.</p>';
        return;
    }
    let html = '<table style="width:100%;font-size:.85rem"><thead><tr><th style="text-align:left">Name</th><th>Algorithm</th><th>File</th><th>Mode</th><th>Size</th><th></th></tr></thead><tbody>';
    keys.forEach(k => {
        html += '<tr>'
              + '<td style="font-weight:600">' + esc(k.name) + '</td>'
              + '<td>' + esc(k.algorithm || 'hmac-sha256') + '</td>'
              + '<td style="font-family:var(--mono);font-size:.76rem">' + esc(k.file || '') + '</td>'
              + '<td>' + esc(k.mode || '') + '</td>'
              + '<td>' + esc(k.size || '') + '</td>'
              + '<td style="text-align:right"><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="rotateKey(\'' + esc(k.name) + '\')" title="Rotation requires coordinated secondary push — manual operation">Rotate</button></td>'
              + '</tr>';
    });
    html += '</tbody></table>';
    document.getElementById('keys-table').innerHTML = html;
}

async function createKey(){
    const name = (document.getElementById('new-tsig-name').value || '').trim();
    const algo = document.getElementById('new-tsig-algo').value;
    if (!name){ alert('Key name is required'); return; }
    if (!/^[A-Za-z0-9_\-]{1,64}$/.test(name)){ alert('Invalid key name'); return; }
    const btn = document.getElementById('btn-create-tsig');
    btn.disabled = true;
    const r = await dnsPost('create_key', {name: name, algorithm: algo});
    btn.disabled = false;
    if (!r || !r.ok){
        alert('Create failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    document.getElementById('new-tsig-name').value = '';
    alert('Key ' + name + ' generated. Reference it from named.conf via:\n\nkeys { "' + name + '"; };');
    await loadKeys();
}

async function rotateKey(name){
    // Step 1: ask the agent which zones + secondaries reference this key.
    const pv = await dnsPost('rotate_preview', {name: name});
    if (!pv || !pv.ok){
        alert('Rotation preview failed: ' + ((pv && pv.error) || 'unknown error'));
        return;
    }
    const data = pv.data || {};
    const zones = data.zones || [];
    const secs  = data.secondaries || [];
    const targets = data.rotate_targets || [];

    // Step 2: confirm dialog. We use a native confirm + prompt-for-name
    // so the operator has to literally re-type the key name to proceed —
    // belt-and-braces against fat-fingered clicks.
    const summary =
        'Rotate TSIG key "' + name + '"?\n\n' +
        'Zones referencing this key: ' + (zones.length ? zones.join(', ') : '(none detected)') + '\n' +
        'Secondaries notified by zones: ' + (secs.length ? secs.join(', ') : '(none detected)') + '\n' +
        'Rotation targets (agents the new key will install on): ' + (targets.length ? targets.join(', ') : '(none configured)') + '\n\n' +
        'Mid-rotation, AXFR is paused. Old key is archived as <name>.key.old.<ts>.\n\n' +
        'To confirm, type the key name exactly:';
    const typed = prompt(summary, '');
    if (typed === null) return;
    if (typed !== name){
        alert('Confirmation token did not match — rotation aborted.');
        return;
    }
    // Final hard confirm.
    if (!confirm('FINAL: rotate "' + name + '" across ' + zones.length + ' zone(s) and ' + targets.length + ' secondary agent(s)?')) return;

    // Step 3: commit.
    const r = await dnsPost('rotate_commit', {name: name, confirm: name});
    if (!r || !r.ok){
        alert('Rotation failed: ' + ((r && r.error) || 'unknown error'));
        await loadKeys();
        return;
    }
    const d = r.data || {};
    const okList = d.pushed_ok || [];
    const failList = d.pushed_failed || [];
    let msg = 'Rotation OK.\n\n' +
              'Zones reloaded: ' + (d.zones || []).length + '\n' +
              'Secondaries pushed: ' + okList.join(', ') + '\n';
    if (failList.length){
        msg += 'Failed pushes:\n' + failList.map(f => '  - ' + f.server + ': ' + f.error).join('\n');
    }
    msg += '\nBackup: ' + (d.backup || '');
    alert(msg);
    await loadKeys();
    await loadHistory();
}

async function loadHistory(){
    const r = await dnsPost('rotate_history', {});
    const el = document.getElementById('rotation-history');
    if (!el) return;
    if (!r || !r.ok){
        el.innerHTML = '<p class="ec2-empty" style="color:#dc2626">' + esc((r && r.error) || 'history unavailable') + '</p>';
        return;
    }
    const rows = (r.data && r.data.rows) || [];
    if (!rows.length){
        el.innerHTML = '<p class="ec2-empty">No rotations recorded yet.</p>';
        return;
    }
    let html = '<table style="width:100%;font-size:.78rem"><thead><tr><th style="text-align:left">Key</th><th>Status</th><th>Step</th><th>Started</th><th>Zones</th><th>Sec OK/Fail</th></tr></thead><tbody>';
    rows.forEach(r => {
        html += '<tr>'
              + '<td>' + esc(r.key_name) + '</td>'
              + '<td>' + esc(r.status)   + '</td>'
              + '<td>' + esc(r.step)     + '</td>'
              + '<td>' + esc(r.started_at) + '</td>'
              + '<td>' + esc(r.zones_count) + '</td>'
              + '<td>' + esc(r.secondaries_ok) + ' / ' + esc(r.secondaries_failed) + '</td>'
              + '</tr>';
    });
    html += '</tbody></table>';
    el.innerHTML = html;
}

window.addEventListener('load', () => { loadKeys(); loadHistory(); });
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

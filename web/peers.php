<?php
// peers.php — StackSmith federation peer management.
//
// Two tabs:
//   - "Peers" — outbound federation (this StackSmith pulls FROM these)
//   - "Tokens" — bearer tokens this StackSmith ISSUES so peers can pull from us
//
// Same page runs on both .local and .com. Both sides are simultaneously
// master and leaf — symmetric peering.

$page_id    = 'peers';
$page_title = 'Federation Peers';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

$peers  = db_rows("SELECT id, name, base_url, is_active, last_status, last_seen_at,
                          last_error, poll_interval_s, created_at
                   FROM ss_peers ORDER BY name");
$tokens = db_rows("SELECT id, name, token_prefix, scope, is_active,
                          last_used_at, last_used_ip, created_at
                   FROM ss_api_tokens ORDER BY created_at DESC");
?>

<div class="page-header">
    <h1>Federation Peers</h1>
    <p>Symmetric peering — this <code><?= h(ss_env_mode()) ?></code> StackSmith both polls peers and serves a read-only API to them.</p>
</div>

<div class="tabs" id="tabs">
    <button class="tab active" data-t="peers">Peers (<?= count($peers) ?>)</button>
    <button class="tab" data-t="tokens">API Tokens (<?= count($tokens) ?>)</button>
    <button class="tab" data-t="cache">Cached clusters</button>
</div>

<!-- ── PEERS TAB ─────────────────────────────────────────────────── -->
<div class="tab-content active" id="t-peers">
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">Add peer</div>
        <form onsubmit="addPeer(event)" style="padding:.5rem;display:grid;grid-template-columns:1fr 2fr 2fr auto;gap:.6rem;align-items:end">
            <div>
                <label style="font-size:.78rem;color:var(--text-secondary)">Name</label>
                <input id="p-name" required placeholder="stacksmith.mcaster1.com" style="width:100%;padding:.4rem;border:1px solid var(--border-light);border-radius:4px">
            </div>
            <div>
                <label style="font-size:.78rem;color:var(--text-secondary)">Base URL</label>
                <input id="p-url" required placeholder="https://stacksmith.mcaster1.com" style="width:100%;padding:.4rem;border:1px solid var(--border-light);border-radius:4px">
            </div>
            <div>
                <label style="font-size:.78rem;color:var(--text-secondary)">Bearer token (issued by peer)</label>
                <input id="p-token" required type="password" placeholder="64-hex-char token" style="width:100%;padding:.4rem;border:1px solid var(--border-light);border-radius:4px">
            </div>
            <div><button type="submit" class="btn btn-primary btn-sm">Add</button></div>
            <div style="grid-column:1/-1;font-size:.75rem;color:var(--text-secondary)">
                The peer must have issued you a token via its <em>API Tokens</em> tab. Paste it here. Token is stored encrypted at rest and never shown again.
            </div>
            <div id="p-result" style="grid-column:1/-1;font-size:.82rem"></div>
        </form>
    </div>

    <?php if (!$peers): ?>
        <div class="card" style="padding:1rem;color:var(--text-secondary)">No peers configured yet.</div>
    <?php else: ?>
    <div class="grid-2">
        <?php foreach ($peers as $p): ?>
        <div class="card" <?= $p['is_active'] ? '' : 'style="opacity:.55"' ?>>
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem">
                <h3><?= h($p['name']) ?></h3>
                <?php
                $st = $p['last_status'] ?? '';
                $cls = $st === 'ok' ? 'badge-green'
                     : ($st === 'auth_failed' || $st === 'unreachable' || $st === 'error' ? 'badge-red'
                     : ($st === 'timeout' ? 'badge-amber' : 'badge-gray'));
                ?>
                <span class="badge <?= $cls ?>"><?= h($st ?: 'never') ?></span>
            </div>
            <table style="font-size:.82rem;width:100%">
                <tr><td style="color:var(--text-secondary);width:120px">Base URL</td><td><code><?= h($p['base_url']) ?></code></td></tr>
                <tr><td style="color:var(--text-secondary)">Poll interval</td><td><?= (int)$p['poll_interval_s'] ?>s</td></tr>
                <tr><td style="color:var(--text-secondary)">Last seen</td><td><?= h($p['last_seen_at'] ?? '—') ?></td></tr>
                <?php if (!empty($p['last_error'])): ?>
                <tr><td style="color:var(--text-secondary)">Last error</td><td style="color:var(--red);font-size:.75rem"><?= h($p['last_error']) ?></td></tr>
                <?php endif; ?>
            </table>
            <div style="display:flex;gap:.3rem;margin-top:.8rem">
                <button class="btn btn-primary btn-sm" onclick="pullPeer(<?= (int)$p['id'] ?>, this)">Pull now</button>
                <button class="btn btn-ghost btn-sm" onclick="if(confirm('Remove peer <?= h($p['name']) ?>?'))removePeer(<?= (int)$p['id'] ?>)">Remove</button>
                <a href="?tab=cache&peer_id=<?= (int)$p['id'] ?>" class="btn btn-ghost btn-sm">Cached clusters</a>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<!-- ── TOKENS TAB ────────────────────────────────────────────────── -->
<div class="tab-content" id="t-tokens">
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">Issue API token</div>
        <form onsubmit="issueToken(event)" style="padding:.5rem;display:grid;grid-template-columns:2fr 1fr auto;gap:.6rem;align-items:end">
            <div>
                <label style="font-size:.78rem;color:var(--text-secondary)">Name (peer label)</label>
                <input id="t-name" required placeholder="peer:stacksmith.mcaster1.com" style="width:100%;padding:.4rem;border:1px solid var(--border-light);border-radius:4px">
            </div>
            <div>
                <label style="font-size:.78rem;color:var(--text-secondary)">Scope</label>
                <select id="t-scope" style="width:100%;padding:.4rem;border:1px solid var(--border-light);border-radius:4px">
                    <option value="readonly" selected>readonly</option>
                    <option value="full">full</option>
                </select>
            </div>
            <div><button type="submit" class="btn btn-primary btn-sm">Issue</button></div>
            <div id="t-result" style="grid-column:1/-1;font-size:.82rem"></div>
        </form>
    </div>

    <div class="card">
        <div class="card-header">Issued tokens</div>
        <?php if (!$tokens): ?>
            <div style="padding:1rem;color:var(--text-secondary)">No tokens issued yet.</div>
        <?php else: ?>
        <table>
            <tr><th>Name</th><th>Prefix</th><th>Scope</th><th>Last used</th><th>Status</th><th>Created</th><th></th></tr>
            <?php foreach ($tokens as $t): ?>
            <tr>
                <td><?= h($t['name']) ?></td>
                <td><code><?= h($t['token_prefix']) ?>…</code></td>
                <td><span class="badge badge-gray"><?= h($t['scope']) ?></span></td>
                <td><?= h($t['last_used_at'] ?? '—') ?><?php if (!empty($t['last_used_ip'])) echo ' <span style="color:var(--text-secondary);font-size:.72rem">'.h($t['last_used_ip']).'</span>'; ?></td>
                <td><?= $t['is_active'] ? '<span class="badge badge-green">active</span>' : '<span class="badge badge-red">revoked</span>' ?></td>
                <td style="font-size:.72rem"><?= h($t['created_at']) ?></td>
                <td><?php if ($t['is_active']): ?><button class="btn btn-xs" style="color:var(--red)" onclick="if(confirm('Revoke <?= h($t['name']) ?>?'))revokeToken(<?= (int)$t['id'] ?>)">Revoke</button><?php endif; ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- ── CACHE TAB ─────────────────────────────────────────────────── -->
<div class="tab-content" id="t-cache">
    <div class="card">
        <div class="card-header">Federated cluster cache <span style="font-size:.78rem;color:var(--text-secondary);margin-left:.5rem">(read-only snapshot from peers)</span></div>
        <div id="cache-body" style="padding:.5rem">Loading...</div>
    </div>
</div>

<script>
const PA = '/api/peers/v1/?api=';
async function J(action, body){
    const init = {credentials:'same-origin', headers:{'Content-Type':'application/json'}};
    if (body !== undefined) { init.method='POST'; init.body=JSON.stringify(body); }
    const r = await fetch(PA + action, init);
    return r.json();
}

document.querySelectorAll('#tabs .tab').forEach(t => t.addEventListener('click', () => {
    document.querySelectorAll('#tabs .tab').forEach(x => x.classList.remove('active'));
    document.querySelectorAll('.tab-content').forEach(x => x.classList.remove('active'));
    t.classList.add('active');
    document.getElementById('t-' + t.dataset.t).classList.add('active');
    if (t.dataset.t === 'cache') loadCache();
}));

async function addPeer(e){
    e.preventDefault();
    const r = document.getElementById('p-result');
    r.textContent = 'Adding...';
    const res = await J('add-peer', {
        name: document.getElementById('p-name').value.trim(),
        base_url: document.getElementById('p-url').value.trim(),
        bearer_token: document.getElementById('p-token').value
    });
    if (res.ok) { r.style.color = 'var(--dnas-green)'; r.textContent = 'Added — pulling now…'; await J('pull-peer', {id: res.peer.id}); setTimeout(()=>location.reload(), 1000); }
    else        { r.style.color = 'var(--red)';        r.textContent = 'Failed: ' + (res.error || '?'); }
}

async function pullPeer(id, btn){
    const orig = btn.textContent;
    btn.disabled = true; btn.textContent = 'Pulling...';
    const res = await J('pull-peer', {id});
    if (res.ok) { btn.textContent = 'OK ('+res.rows_changed+')'; setTimeout(()=>location.reload(), 1000); }
    else        { btn.textContent = 'Failed'; setTimeout(()=>{ btn.textContent=orig; btn.disabled=false; }, 2000); }
}

async function removePeer(id){ const res = await J('remove-peer', {id}); if (res.ok) location.reload(); }

async function issueToken(e){
    e.preventDefault();
    const r = document.getElementById('t-result');
    r.textContent = 'Issuing...';
    const res = await J('issue-token', {
        name: document.getElementById('t-name').value.trim(),
        scope: document.getElementById('t-scope').value
    });
    if (res.ok) {
        r.innerHTML = 'Token issued — copy this now, it will not be shown again:<br><code style="display:block;padding:.5rem;background:var(--bg-light);border:1px solid var(--border-light);border-radius:4px;margin-top:.3rem;word-break:break-all">' + res.token + '</code>';
        r.style.color = 'var(--dnas-green)';
    } else {
        r.style.color = 'var(--red)'; r.textContent = 'Failed: ' + (res.error || '?');
    }
}

async function revokeToken(id){ const res = await J('revoke-token', {id}); if (res.ok) location.reload(); }

async function loadCache(){
    const params = new URLSearchParams(location.search);
    const peerId = params.get('peer_id') || '';
    const res = await J('cached-clusters' + (peerId ? '&peer_id=' + peerId : ''));
    const rows = res.rows || [];
    const body = document.getElementById('cache-body');
    if (!rows.length) { body.innerHTML = '<span style="color:var(--text-secondary)">No cached clusters yet — add a peer and pull.</span>'; return; }
    let h = '<table><tr><th>Peer</th><th>Cluster</th><th>Env</th><th>Region</th><th>API</th><th>Status</th><th>Nodes</th><th>Fetched</th></tr>';
    rows.forEach(r => {
        h += '<tr><td>peer#'+r.peer_id+'</td><td><strong>'+r.name+'</strong></td><td><span class="badge badge-gray">'+r.environment+'</span></td><td>'+(r.region||'—')+'</td><td><code>'+(r.api_server_url||'—')+'</code></td><td>'+(r.last_status||'—')+'</td><td>'+(r.nodes_ready??'—')+'/'+(r.nodes_total??'—')+'</td><td style="font-size:.72rem">'+r.fetched_at+'</td></tr>';
    });
    body.innerHTML = h + '</table>';
}

// Auto-load cache tab if URL has tab=cache
if (new URLSearchParams(location.search).get('tab') === 'cache') {
    document.querySelector('#tabs .tab[data-t="cache"]').click();
}
</script>

<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

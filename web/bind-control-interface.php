<?php
/**
 * BIND9 Control Interface — Webmin parity page.
 *
 * Edits the controls{} stanza, shows /etc/bind/rndc.key permissions WITHOUT
 * exposing the secret bytes, and ships a Setup RNDC wizard that regenerates
 * the rndc-key (with confirmation, double-confirmation for production).
 *
 * Phase 1 scaffold. Key bytes are NEVER returned over the API surface.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND Control Interface';

require_once __DIR__ . '/app/inc/bind-shared.php';

/**
 * Validate one entry in the controls{} allow{ } list — IP, IP/CIDR, or ACL
 * name. Used by save_controls below.
 */
function bind_ctl_validate_allow(string $e): ?string {
    $e = trim($e);
    if ($e === '' || strlen($e) > 128) return null;
    if (preg_match('/[\x00-\x1f;|`$<>\'"]/', $e)) return null;
    if (preg_match('#^[0-9a-fA-F:.]+(/\d{1,3})?$#', $e)) return $e;
    if (preg_match('/^[A-Za-z0-9_\-]+$/', $e)) return $e;
    return null;
}

function bind_ctl_validate_keyname(string $k): ?string {
    $k = trim($k);
    if ($k === '' || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $k)) return null;
    return $k;
}

bind_handle_ajax([
    'load' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/control-interface/rndc');
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];

        $present = !empty($resp['present']);
        $controls = [
            'address' => (string)($resp['address'] ?? '127.0.0.1'),
            'port'    => (int)($resp['port'] ?? 953),
            'allow'   => $present ? ['127.0.0.1'] : [],
            'keys'    => $resp['key_name'] ? [(string)$resp['key_name']] : ['rndc-key'],
        ];
        return [
            'ok'     => true,
            'config' => [
                'controls' => $controls,
                'rndc_key' => [
                    'path'      => (string)($resp['key_path'] ?? '/etc/bind/rndc.key'),
                    'mode'      => (string)($resp['key_mode'] ?? '0640'),
                    'owner'     => (string)($resp['key_owner'] ?? 'root:bind'),
                    'algorithm' => 'hmac-sha256',
                    'secret_present' => $present,
                ],
                'controls_present' => $present,
            ],
        ];
    },
    'save' => function (array $p, array $u): array {
        $address = trim((string)($p['address'] ?? '127.0.0.1'));
        if (!filter_var($address, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'error' => 'invalid listen address'];
        }
        $port = (int)($p['port'] ?? 953);
        if ($port <= 0 || $port > 65535) return ['ok' => false, 'error' => 'invalid port'];

        $rawAllow = $p['allow'] ?? [];
        if (is_string($rawAllow)) $rawAllow = preg_split('/[\r\n,]+/', $rawAllow) ?: [];
        $allow = [];
        foreach ((array)$rawAllow as $a) {
            $a = trim((string)$a);
            if ($a === '') continue;
            $v = bind_ctl_validate_allow($a);
            if ($v === null) return ['ok' => false, 'error' => 'invalid allow entry: ' . $a];
            $allow[] = $v;
        }
        if (!$allow) $allow = ['127.0.0.1'];

        $rawKeys = $p['keys'] ?? [];
        if (is_string($rawKeys)) $rawKeys = preg_split('/[\r\n,]+/', $rawKeys) ?: [];
        $keys = [];
        foreach ((array)$rawKeys as $k) {
            $k = trim((string)$k);
            if ($k === '') continue;
            $v = bind_ctl_validate_keyname($k);
            if ($v === null) return ['ok' => false, 'error' => 'invalid key name: ' . $k];
            $keys[] = $v;
        }
        if (!$keys) $keys = ['rndc-key'];

        // Render the controls{} stanza in-place and ship via section PUT.
        $stanza  = "controls {\n";
        $stanza .= "    inet " . $address . " port " . $port . " allow {";
        $stanza .= ' ' . implode('; ', $allow) . '; }';
        $stanza .= ' keys {';
        foreach ($keys as $k) $stanza .= ' "' . $k . '";';
        $stanza .= " };\n};";

        $resp = bind_agent('/dns/named-options/section?name=controls', 'PUT', ['stanza' => $stanza]);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    'regenerate_key' => function (array $p, array $u): array {
        // The agent contract requires {"confirm": true}. We mirror that on
        // the PHP side for defence-in-depth.
        if (empty($p['confirm']) || $p['confirm'] !== '1' && $p['confirm'] !== 'true' && $p['confirm'] !== true) {
            return ['ok' => false, 'error' => 'confirmation required — RNDC key regen restarts BIND'];
        }
        $resp = bind_agent('/dns/control-interface/regenerate-key', 'POST', ['confirm' => true]);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
]);

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1000px;margin:0 auto">

<?php bind_page_header(
    'Control Interface',
    'rndc control channel and key management. The rndc.key contents are never echoed — only metadata (mode, owner, algorithm).',
    $icons['config']
); ?>

<?php bind_phase_card(1,
    'Edit controls{} stanza, view rndc.key metadata, and run the Setup RNDC wizard. Key material never leaves the server.',
    [
        '/api/dns/v1/bind/controls/load (GET)',
        '/api/dns/v1/bind/controls/save (POST)',
        '/api/dns/v1/bind/controls/rotate-key (POST)',
    ]
); ?>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>controls{} stanza</span></div>
  <div style="padding:1rem;font-size:.85rem">
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:.75rem">
      <label>Listen address <input type="text" id="ctl-addr" class="ec2-input" placeholder="127.0.0.1"></label>
      <label>Port <input type="number" id="ctl-port" class="ec2-input" min="1" max="65535"></label>
    </div>
    <div style="margin-top:.75rem">
      <label>Allow (one per line) — IP, IP/CIDR, or ACL name</label>
      <textarea id="ctl-allow" class="ec2-input" rows="3" style="font-family:var(--mono);font-size:.78rem;width:100%"></textarea>
    </div>
    <div style="margin-top:.75rem">
      <label>Keys (one per line)</label>
      <textarea id="ctl-keys" class="ec2-input" rows="2" style="font-family:var(--mono);font-size:.78rem;width:100%"></textarea>
    </div>
    <div style="margin-top:.75rem">
      <button id="btn-save-ctl" class="ec2-btn ec2-btn-primary" onclick="saveCtl()">Save controls</button>
    </div>
  </div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>rndc.key (metadata only)</span></div>
  <div id="rndc-meta" style="padding:1rem;font-size:.85rem"><p class="ec2-loading">Loading…</p></div>
</div>

<div class="card">
  <div class="card-header"><span>Setup RNDC wizard</span></div>
  <div style="padding:1rem;font-size:.85rem">
    <p>Regenerates <code>/etc/bind/rndc.key</code> using <code>rndc-confgen -a</code>. Both ns0 and ns1 must be updated within the same maintenance window or the secondary will lose AXFR.</p>
    <ol style="margin:.5rem 0 .5rem 1.25rem">
      <li>Stop in-flight zone updates.</li>
      <li>Run wizard on ns0 (this server).</li>
      <li>Copy the new <code>/etc/bind/rndc.key</code> to ns1.</li>
      <li>Reload BIND on both via <code>rndc reload</code>.</li>
    </ol>
    <button id="btn-rotate-rndc" class="ec2-btn ec2-btn-danger" onclick="rotateRndcKey()">Run wizard</button>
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

async function loadCtl(){
    const r = await dnsPost('load');
    if (!r || !r.ok){
        document.getElementById('rndc-meta').innerHTML =
            '<p class="ec2-empty" style="color:#dc2626">' + esc((r && r.error) || 'load failed') + '</p>';
        return;
    }
    const c = r.config || {};
    const ctl = c.controls || {};
    document.getElementById('ctl-addr').value  = ctl.address || '127.0.0.1';
    document.getElementById('ctl-port').value  = ctl.port || 953;
    document.getElementById('ctl-allow').value = (ctl.allow || []).join('\n');
    document.getElementById('ctl-keys').value  = (ctl.keys  || []).join('\n');

    const k = c.rndc_key || {};
    document.getElementById('rndc-meta').innerHTML =
        '<div>Path: <code>' + esc(k.path || '/etc/bind/rndc.key') + '</code></div>'
        + '<div>Mode: <code>' + esc(k.mode || '?') + '</code> · Owner: <code>' + esc(k.owner || '?') + '</code></div>'
        + '<div>Algorithm: <code>' + esc(k.algorithm || 'hmac-sha256') + '</code></div>'
        + '<div style="margin-top:.4rem;color:var(--text-secondary)">Secret present: ' + (k.secret_present ? 'yes' : 'no') + '. Bytes never displayed.</div>';
}

async function saveCtl(){
    const body = {
        address: document.getElementById('ctl-addr').value,
        port: document.getElementById('ctl-port').value,
        allow: document.getElementById('ctl-allow').value,
        keys:  document.getElementById('ctl-keys').value,
    };
    const btn = document.getElementById('btn-save-ctl');
    btn.disabled = true;
    const r = await dnsPost('save', body);
    btn.disabled = false;
    if (!r || !r.ok){
        alert('Save failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    alert('controls{} updated and BIND reloaded via rndc.');
    await loadCtl();
}

async function rotateRndcKey(){
    const msg = 'WARNING: Regenerating /etc/bind/rndc.key will RESTART BIND on this server.\n\n'
              + 'Both ns0 and ns1 must be updated within the same maintenance window or '
              + 'the secondary will lose AXFR. Continue?';
    if (!confirm(msg)) return;
    const second = prompt('Type REGENERATE to confirm:');
    if (second !== 'REGENERATE'){
        alert('Cancelled.');
        return;
    }
    const btn = document.getElementById('btn-rotate-rndc');
    btn.disabled = true;
    const r = await dnsPost('regenerate_key', {confirm: '1'});
    btn.disabled = false;
    if (!r || !r.ok){
        alert('Regenerate failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    alert('rndc.key regenerated. BIND has been restarted. Copy /etc/bind/rndc.key to ns1 and reload it.');
    await loadCtl();
}

window.addEventListener('load', loadCtl);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

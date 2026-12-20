<?php
/**
 * BIND9 TLS — DNS-over-TLS (DoT) and DNS-over-HTTPS (DoH).
 *
 * BIND 9.18+ supports DoT/DoH natively. This page enables/disables each
 * listener and points BIND at the correct LE cert under
 * /etc/letsencrypt/live/ns0.mcaster1.net/. Scaffolds only — listening-port
 * detection lands when the agent /dns/tls/status endpoint exists.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND TLS (DoT / DoH)';

require_once __DIR__ . '/app/inc/bind-shared.php';

bind_handle_ajax([
    'load' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/tls/status');
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];

        return [
            'ok'     => true,
            'config' => [
                'dot_enabled'  => !empty($resp['dot_configured']),
                'dot_port'     => 853,
                'doh_enabled'  => !empty($resp['doh_configured']),
                'doh_port'     => 443,
                'doh_path'     => '/dns-query',
                'cert_dir'     => dirname((string)($resp['cert_path'] ?? '/etc/letsencrypt/live/ns0.mcaster1.net/fullchain.pem')),
                'cert_path'    => (string)($resp['cert_path'] ?? ''),
                'key_path'     => (string)($resp['key_path']  ?? ''),
                'cert_present' => !empty($resp['tls_stanza_present']),
                'listening'    => [
                    'dot' => !empty($resp['dot_listening']),
                    'doh' => !empty($resp['doh_listening']),
                ],
                // Cert metadata for the issue cards. Agent returns empty
                // arrays when the cert isn't present yet.
                'active_cert'  => is_array($resp['active_cert'] ?? null) ? $resp['active_cert'] : [],
                'ns0_cert'     => is_array($resp['ns0_cert']    ?? null) ? $resp['ns0_cert']    : [],
                'ns1_cert'     => is_array($resp['ns1_cert']    ?? null) ? $resp['ns1_cert']    : [],
            ],
        ];
    },
    'enable_dot' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/tls/enable?proto=dot', 'POST', [
            'cert_path' => (string)($p['cert_path'] ?? ''),
            'key_path'  => (string)($p['key_path'] ?? ''),
            'port'      => (int)($p['port'] ?? 853) ?: 853,
        ]);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    'disable_dot' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/tls/enable?proto=dot', 'POST', ['disable' => true]);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    'enable_doh' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/tls/enable?proto=doh', 'POST', [
            'cert_path' => (string)($p['cert_path'] ?? ''),
            'key_path'  => (string)($p['key_path'] ?? ''),
            'port'      => (int)($p['port'] ?? 443) ?: 443,
            'path'      => (string)($p['path'] ?? '/dns-query'),
        ]);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    'disable_doh' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/tls/enable?proto=doh', 'POST', ['disable' => true]);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true, 'data' => $resp];
    },
    /**
     * Issue an LE cert for ns0.mcaster1.net or ns1.mcaster1.net via the
     * agent's /dns/tls/issue endpoint (which wraps certbot --webroot, then
     * optionally rewrites the named.conf.options tls{} stanza). The agent
     * enforces the host allow-list — we still validate here for clarity.
     */
    'issue_cert' => function (array $p, array $u): array {
        $domain = strtolower(trim((string)($p['domain'] ?? '')));
        if (!in_array($domain, ['ns0.mcaster1.net', 'ns1.mcaster1.net'], true)) {
            return ['ok' => false, 'error' => 'domain must be ns0.mcaster1.net or ns1.mcaster1.net'];
        }
        $enableAfter = !empty($p['enable_after']);
        $resp = bind_agent('/dns/tls/issue', 'POST', [
            'domain'       => $domain,
            'webroot'      => '/var/www/letsencrypt',
            'enable_after' => $enableAfter,
        ]);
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
    'BIND TLS — DoT &amp; DoH',
    'DNS-over-TLS (port 853) and DNS-over-HTTPS (port 443) listeners. Cert pulled from /etc/letsencrypt/live/ns0.mcaster1.net/.',
    $icons['dnssec']
); ?>

<?php bind_phase_card(1,
    'Toggle DoT/DoH, pick cert directory, validate listening sockets via "ss -tlnp", and offer LE cert issuance for ns0/ns1.',
    [
        '/api/dns/v1/bind/tls/status (GET)',
        '/api/dns/v1/bind/tls/save (POST)',
        '/api/dns/v1/bind/tls/issue-cert (POST)',
    ]
); ?>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Listener status</span></div>
  <div id="tls-status" style="padding:1rem;font-size:.85rem"><p class="ec2-loading">Loading…</p></div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>DNS-over-TLS</span></div>
  <div style="padding:1rem;font-size:.85rem">
    <label><input type="checkbox" id="dot_enabled"> Enable DoT on port <input type="number" id="dot_port" class="ec2-input" style="width:90px" min="1" max="65535"></label>
    <div style="margin-top:.5rem">
      <button id="btn-apply-dot" class="ec2-btn ec2-btn-primary ec2-btn-sm" onclick="applyDot()">Apply DoT</button>
    </div>
  </div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>DNS-over-HTTPS</span></div>
  <div style="padding:1rem;font-size:.85rem">
    <label><input type="checkbox" id="doh_enabled"> Enable DoH on port <input type="number" id="doh_port" class="ec2-input" style="width:90px" min="1" max="65535"> path <input type="text" id="doh_path" class="ec2-input" style="width:160px"></label>
    <div style="margin-top:.5rem">
      <button id="btn-apply-doh" class="ec2-btn ec2-btn-primary ec2-btn-sm" onclick="applyDoh()">Apply DoH</button>
    </div>
  </div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>TLS certificates</span></div>
  <div style="padding:1rem;font-size:.85rem">
    <label>Active cert directory <input type="text" id="cert_dir" class="ec2-input" readonly></label>
    <div id="cert-state" style="margin-top:.5rem;color:var(--text-secondary)"></div>
  </div>
  <div style="padding:0 1rem 1rem;display:grid;grid-template-columns:repeat(auto-fill,minmax(360px,1fr));gap:.75rem">
    <div class="card" style="padding:.75rem">
      <div style="display:flex;align-items:center;justify-content:space-between">
        <div style="font-weight:600">ns0.mcaster1.net</div>
        <div>
          <button class="ec2-btn ec2-btn-sm" onclick="issueCert('ns0.mcaster1.net', false)">Issue</button>
          <button class="ec2-btn ec2-btn-primary ec2-btn-sm" onclick="issueCert('ns0.mcaster1.net', true)" title="Issue + wire into named.conf.options tls{} + DoT 853">Issue + bind</button>
        </div>
      </div>
      <div id="ns0-meta" style="margin-top:.4rem;font-size:.78rem;color:var(--text-secondary)">Loading…</div>
    </div>
    <div class="card" style="padding:.75rem">
      <div style="display:flex;align-items:center;justify-content:space-between">
        <div style="font-weight:600">ns1.mcaster1.net</div>
        <div>
          <button class="ec2-btn ec2-btn-sm" onclick="issueCert('ns1.mcaster1.net', false)">Issue</button>
          <button class="ec2-btn ec2-btn-primary ec2-btn-sm" onclick="issueCert('ns1.mcaster1.net', true)" title="Issue + wire into named.conf.options tls{} + DoT 853">Issue + bind</button>
        </div>
      </div>
      <div id="ns1-meta" style="margin-top:.4rem;font-size:.78rem;color:var(--text-secondary)">Loading…</div>
    </div>
  </div>
  <div style="padding:0 1rem 1rem;color:var(--text-secondary);font-size:.78rem">
    "Issue" runs <code>certbot --webroot -w /var/www/letsencrypt</code> for the chosen ns host. "Issue + bind" also rewrites the named.conf.options <code>tls local-tls</code> stanza to point at the freshly-issued cert and ensures the DoT 853 listener is wired. DoH 443 is managed via the toggle above.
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

let tlsState = { config: {} };

async function loadTls(){
    const r = await dnsPost('load');
    if (!r || !r.ok){
        document.getElementById('tls-status').innerHTML =
            '<p class="ec2-empty" style="color:#dc2626">' + esc((r && r.error) || 'load failed') + '</p>';
        return;
    }
    const c = r.config || {};
    tlsState.config = c;
    const setChk = (id, v) => { const el = document.getElementById(id); if (el) el.checked = !!v; };
    const setVal = (id, v) => { const el = document.getElementById(id); if (el && v != null) el.value = String(v); };
    setChk('dot_enabled', c.dot_enabled); setVal('dot_port', c.dot_port || 853);
    setChk('doh_enabled', c.doh_enabled); setVal('doh_port', c.doh_port || 443); setVal('doh_path', c.doh_path || '/dns-query');
    setVal('cert_dir', c.cert_dir);

    const lst = c.listening || {};
    document.getElementById('tls-status').innerHTML =
        '<div>DoT (' + esc(c.dot_port || 853) + '): ' + (lst.dot ? '<span class="badge badge-green">listening</span>' : '<span class="badge badge-gray">not listening</span>') + '</div>'
        + '<div>DoH (' + esc(c.doh_port || 443) + '): ' + (lst.doh ? '<span class="badge badge-green">listening</span>' : '<span class="badge badge-gray">not listening</span>') + '</div>'
        + '<div style="margin-top:.4rem;color:var(--text-secondary)">tls{} stanza: ' + (c.cert_present ? '<span class="badge badge-green">present</span>' : '<span class="badge badge-gray">not configured</span>') + '</div>';

    document.getElementById('cert-state').textContent = c.cert_path
        ? 'cert: ' + c.cert_path + (c.key_path ? ' · key: ' + c.key_path : '')
        : 'Cert path not set on agent.';

    // Render ns0 / ns1 metadata cards.
    renderCertMeta('ns0-meta', tlsState.config.ns0_cert);
    renderCertMeta('ns1-meta', tlsState.config.ns1_cert);
}

function renderCertMeta(elId, meta){
    const el = document.getElementById(elId);
    if (!el) return;
    if (!meta || !meta.present){
        el.innerHTML = '<span style="color:var(--text-secondary)">Cert not issued yet — click <strong>Issue</strong> to request via Let\'s Encrypt.</span>';
        return;
    }
    if (meta.error){
        el.innerHTML = '<span style="color:#dc2626">parse error: ' + esc(meta.error) + '</span>';
        return;
    }
    const days = (typeof meta.expires_in_days === 'number') ? meta.expires_in_days : null;
    const exp = (days != null) ? (days < 0 ? 'EXPIRED ' + (-days) + 'd ago'
                                  : days < 14 ? days + 'd left (renew soon)'
                                  : days + 'd left') : '?';
    el.innerHTML =
        '<div>subject: <code>' + esc(meta.subject || '?') + '</code></div>'
        + '<div>issuer: <code>' + esc(meta.issuer || '?') + '</code></div>'
        + '<div>not_after: <code>' + esc(meta.not_after || '?') + '</code> (' + esc(exp) + ')</div>'
        + '<div style="font-size:.74rem">SAN: ' + esc((meta.san || []).join(', ') || '(none)') + '</div>';
}

async function issueCert(domain, enableAfter){
    const verb = enableAfter ? 'issue + wire bind' : 'issue';
    if (!confirm('Run ' + verb + ' for ' + domain + '?\n\nThis runs certbot --webroot --non-interactive against the existing /var/www/letsencrypt directory. ' + (enableAfter ? 'On success the named.conf.options tls{} stanza will be rewritten and DoT 853 listener wired.' : 'No bind config changes will be made.'))) return;
    const r = await dnsPost('issue_cert', {domain: domain, enable_after: enableAfter ? '1' : ''});
    if (!r || !r.ok){
        alert('Issue failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    const d = r.data || {};
    let msg = 'Cert ' + (d.already_issued ? 'already' : 'newly') + ' issued for ' + domain + '.\n';
    msg += 'cert: ' + (d.cert_path || '?') + '\nkey: ' + (d.key_path || '?') + '\n';
    if (d.stanza_updated) msg += '\nnamed.conf.options tls{} stanza rewritten + reloaded.';
    if (d.cert && d.cert.not_after) msg += '\nexpires: ' + d.cert.not_after;
    alert(msg);
    await loadTls();
}

async function applyDot(){
    const enabled = document.getElementById('dot_enabled').checked;
    const port = parseInt(document.getElementById('dot_port').value || '853', 10);
    const btn = document.getElementById('btn-apply-dot');
    btn.disabled = true;
    const action = enabled ? 'enable_dot' : 'disable_dot';
    const body = enabled ? { port: port,
                              cert_path: tlsState.config.cert_path || '',
                              key_path:  tlsState.config.key_path  || '' } : {};
    const r = await dnsPost(action, body);
    btn.disabled = false;
    if (!r || !r.ok){
        alert('DoT update failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    alert('DoT ' + (enabled ? 'enabled' : 'disabled') + '. BIND reloaded via rndc.');
    await loadTls();
}

async function applyDoh(){
    const enabled = document.getElementById('doh_enabled').checked;
    const port = parseInt(document.getElementById('doh_port').value || '443', 10);
    const path = (document.getElementById('doh_path').value || '/dns-query').trim();
    const btn = document.getElementById('btn-apply-doh');
    btn.disabled = true;
    const action = enabled ? 'enable_doh' : 'disable_doh';
    const body = enabled ? { port: port, path: path,
                              cert_path: tlsState.config.cert_path || '',
                              key_path:  tlsState.config.key_path  || '' } : {};
    const r = await dnsPost(action, body);
    btn.disabled = false;
    if (!r || !r.ok){
        alert('DoH update failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    alert('DoH ' + (enabled ? 'enabled' : 'disabled') + '. BIND reloaded via rndc.');
    await loadTls();
}

window.addEventListener('load', loadTls);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

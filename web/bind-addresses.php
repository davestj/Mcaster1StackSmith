<?php
/**
 * BIND9 Addresses & Topology — Webmin parity page.
 *
 * Edits listen-on / listen-on-v6 / query-source / notify-source stanzas in
 * named.conf.options. Per-interface bind toggles, source IP overrides.
 *
 * Phase 1 scaffold.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND Addresses & Topology';

require_once __DIR__ . '/app/inc/bind-shared.php';

/**
 * Validate a listen-on entry: an IPv4/IPv6 literal or "any".
 */
function bind_addr_validate_listen(string $v, bool $v6 = false): ?string {
    $v = trim($v);
    if ($v === '') return null;
    if (strtolower($v) === 'any') return 'any';
    if (strtolower($v) === 'none') return 'none';
    $flag = $v6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;
    if (filter_var($v, FILTER_VALIDATE_IP, $flag)) return $v;
    return null;
}

/**
 * Validate `address <ip|*> [port <num|*>]` shape used by query-source and
 * notify-source. The agent enforces the same regex; we double-validate here
 * so a bad entry never even hits the wire.
 */
function bind_addr_validate_source(string $v): ?string {
    $v = trim($v);
    if ($v === '') return '';
    if (!preg_match('/^address\s+(\*|[0-9a-fA-F:.]+)(\s+port\s+(\*|\d{1,5}))?$/', $v)) return null;
    return $v;
}

bind_handle_ajax([
    'load' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/addresses/listen');
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];

        $v4 = $resp['v4'] ?? [];
        $v6 = $resp['v6'] ?? [];
        $qs = (string)($resp['query_source']  ?? '');
        $ns = (string)($resp['notify_source'] ?? '');
        return [
            'ok'     => true,
            'config' => [
                'listen_on'     => ['port' => 53, 'addresses' => $v4 ?: ['any']],
                'listen_on_v6'  => ['port' => 53, 'addresses' => $v6 ?: ['any']],
                'query_source'  => $qs !== '' ? $qs : 'address * port *',
                'notify_source' => $ns !== '' ? $ns : 'address *',
                'interfaces'    => [],
            ],
        ];
    },
    'save' => function (array $p, array $u): array {
        $rawV4 = $p['listen_v4'] ?? '';
        $rawV6 = $p['listen_v6'] ?? '';
        $listV4 = is_array($rawV4) ? $rawV4 : (preg_split('/[\r\n,]+/', (string)$rawV4) ?: []);
        $listV6 = is_array($rawV6) ? $rawV6 : (preg_split('/[\r\n,]+/', (string)$rawV6) ?: []);

        $v4 = [];
        foreach ($listV4 as $entry) {
            $entry = trim((string)$entry);
            if ($entry === '') continue;
            $val = bind_addr_validate_listen($entry, false);
            if ($val === null) return ['ok' => false, 'error' => 'invalid IPv4 listen entry: ' . $entry];
            $v4[] = $val;
        }
        $v6 = [];
        foreach ($listV6 as $entry) {
            $entry = trim((string)$entry);
            if ($entry === '') continue;
            $val = bind_addr_validate_listen($entry, true);
            if ($val === null) return ['ok' => false, 'error' => 'invalid IPv6 listen entry: ' . $entry];
            $v6[] = $val;
        }
        // Optional query/notify-source. Empty string = clear the line.
        $body = ['v4' => $v4, 'v6' => $v6];
        if (array_key_exists('query_source', $p)) {
            $val = bind_addr_validate_source((string)$p['query_source']);
            if ($val === null) return ['ok' => false, 'error' => 'invalid query_source — expected "address <ip|*> [port <num|*>]"'];
            $body['query_source'] = $val;
        }
        if (array_key_exists('notify_source', $p)) {
            $val = bind_addr_validate_source((string)$p['notify_source']);
            if ($val === null) return ['ok' => false, 'error' => 'invalid notify_source — expected "address <ip|*> [port <num|*>]"'];
            $body['notify_source'] = $val;
        }
        $resp = bind_agent('/dns/addresses/listen', 'PUT', $body);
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
<main style="padding:1rem;max-width:1100px;margin:0 auto">

<?php bind_page_header(
    'Addresses & Topology',
    'listen-on / listen-on-v6 bindings, query-source, and notify-source for the BIND server. Per-interface toggle and overrides.',
    $icons['hub']
); ?>

<?php bind_phase_card(1,
    'Edit listen / source-address stanzas in named.conf.options without hand-editing the file. Reload via existing rndc reload control.',
    [
        '/api/dns/v1/bind/addresses/load (GET)',
        '/api/dns/v1/bind/addresses/save (POST)',
    ]
); ?>

<form id="addr-form" onsubmit="event.preventDefault();saveAddrs();">
<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Listen Addresses (IPv4)</span></div>
  <div style="padding:1rem;font-size:.85rem">
    <p style="margin:0 0 .4rem;color:var(--text-secondary)">One IPv4 address per line. The agent's stanza editor strips entries that aren't valid IPs, so list explicit IPs (use 0.0.0.0 for wildcard).</p>
    <textarea id="listen_v4" class="ec2-input" rows="4" style="font-family:var(--mono);font-size:.78rem;width:100%" placeholder="135.148.27.174&#10;127.0.0.1"></textarea>
  </div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Listen Addresses (IPv6)</span></div>
  <div style="padding:1rem;font-size:.85rem">
    <p style="margin:0 0 .4rem;color:var(--text-secondary)">One IPv6 address per line. Use ::1 for loopback or :: for wildcard.</p>
    <textarea id="listen_v6" class="ec2-input" rows="3" style="font-family:var(--mono);font-size:.78rem;width:100%" placeholder="::1"></textarea>
  </div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Query / Notify Source</span></div>
  <div style="padding:1rem;font-size:.85rem;display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:.75rem">
    <label>query-source <input type="text" id="query_source" class="ec2-input" placeholder="address * port *"></label>
    <label>notify-source <input type="text" id="notify_source" class="ec2-input" placeholder="address *"></label>
  </div>
  <div style="padding:0 1rem 1rem;font-size:.78rem;color:var(--text-secondary)">Form: <code>address &lt;ip|*&gt; [port &lt;num|*&gt;]</code>. Empty value clears the line.</div>
</div>

<div style="margin-top:1rem">
  <button id="btn-save-addrs" type="submit" class="ec2-btn ec2-btn-primary">Save Changes</button>
</div>
</form>

</main>

<script>
async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false,error:e.message}; }
}
function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

async function loadAddrs(){
    const r = await dnsPost('load');
    if (!r || !r.ok){
        alert('Load failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    const c = r.config || {};

    const l4 = c.listen_on || {};
    document.getElementById('listen_v4').value = (l4.addresses || []).filter(a => a !== 'any').join('\n');

    const l6 = c.listen_on_v6 || {};
    document.getElementById('listen_v6').value = (l6.addresses || []).filter(a => a !== 'any').join('\n');

    document.getElementById('query_source').value  = c.query_source  || '';
    document.getElementById('notify_source').value = c.notify_source || '';
}

async function saveAddrs(){
    const v4 = (document.getElementById('listen_v4').value || '');
    const v6 = (document.getElementById('listen_v6').value || '');
    const qs = (document.getElementById('query_source').value || '').trim();
    const ns = (document.getElementById('notify_source').value || '').trim();
    const btn = document.getElementById('btn-save-addrs');
    btn.disabled = true;
    const r = await dnsPost('save', {
        listen_v4: v4,
        listen_v6: v6,
        query_source: qs,
        notify_source: ns,
    });
    btn.disabled = false;
    if (!r || !r.ok){
        alert('Save failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    alert('Saved. BIND reloaded via rndc.');
    await loadAddrs();
}

window.addEventListener('load', loadAddrs);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

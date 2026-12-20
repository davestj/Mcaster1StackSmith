<?php
/**
 * BIND9 Miscellaneous Options — Webmin parity page.
 *
 * Edits global named.conf.options toggles: recursion, dnssec-validation,
 * version, hostname, server-id, transfer-format, notify, also-notify,
 * max-cache-size, cleaning-interval, interface-interval.
 *
 * Phase 1 scaffold.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND Miscellaneous Options';

require_once __DIR__ . '/app/inc/bind-shared.php';

/**
 * Phase-2 expansion: agent's validSectionName allow-list now covers the
 * full Webmin parity set — recursion, dnssec-validation, version, hostname,
 * server-id, transfer-format, notify, max-cache-size, cleaning-interval,
 * interface-interval (scalar inline) plus also-notify (block-bracketed).
 */
const BIND_MISC_INLINE_KEYS = [
    'recursion', 'dnssec-validation', 'version', 'hostname',
    'server-id', 'transfer-format', 'notify',
    'max-cache-size', 'cleaning-interval', 'interface-interval',
];

function bind_misc_get_inline(string $name): ?string {
    $resp = bind_agent('/dns/named-options/section?name=' . urlencode($name));
    if (!is_array($resp)) return null;
    if (isset($resp['error'])) return null;
    if (!empty($resp['found']) && isset($resp['value'])) {
        return (string)$resp['value'];
    }
    return '';
}

function bind_misc_put_inline(string $name, string $value): array {
    $resp = bind_agent('/dns/named-options/section?name=' . urlencode($name), 'PUT', ['stanza' => $value]);
    if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
    if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
    return ['ok' => true, 'data' => $resp];
}

/**
 * Read the also-notify { ip; ip; }; block by parsing the stanza body returned
 * from /dns/named-options/section?name=also-notify. Returns array of IPs.
 */
function bind_misc_get_also_notify(): array {
    $resp = bind_agent('/dns/named-options/section?name=also-notify');
    if (!is_array($resp) || empty($resp['found'])) return [];
    $stanza = (string)($resp['stanza'] ?? '');
    if ($stanza === '') return [];
    // Pull every dotted-quad / colon-bearing IPv6 between braces.
    $ips = [];
    if (preg_match('/\{(.*)\}/s', $stanza, $m)) {
        $body = $m[1];
        foreach (preg_split('/[;\s]+/', $body) as $tok) {
            $tok = trim($tok);
            if ($tok === '' || $tok === '//') continue;
            if (filter_var($tok, FILTER_VALIDATE_IP)) $ips[] = $tok;
        }
    }
    return $ips;
}

/**
 * Render and PUT an also-notify stanza built from a list of IP strings.
 * An empty list collapses to `also-notify { };` which named accepts.
 */
function bind_misc_put_also_notify(array $ips): array {
    $clean = [];
    foreach ($ips as $ip) {
        $ip = trim((string)$ip);
        if ($ip === '') continue;
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'error' => 'invalid IP in also-notify: ' . $ip];
        }
        $clean[] = $ip;
    }
    $body = '';
    foreach ($clean as $ip) $body .= "    {$ip};\n";
    $stanza = "also-notify {\n{$body}};";
    $resp = bind_agent('/dns/named-options/section?name=also-notify', 'PUT', ['stanza' => $stanza]);
    if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
    if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
    return ['ok' => true, 'data' => $resp];
}

bind_handle_ajax([
    'load' => function (array $p, array $u): array {
        // Pull each supported inline option independently. Agent section GET
        // is cheap (single file read) so 10 calls is still fine.
        $cfg = [
            'recursion'          => bind_misc_get_inline('recursion')          ?? '',
            'dnssec_validation'  => bind_misc_get_inline('dnssec-validation')  ?? '',
            'version'            => bind_misc_get_inline('version')            ?? '',
            'hostname'           => bind_misc_get_inline('hostname')           ?? '',
            'server_id'          => bind_misc_get_inline('server-id')          ?? '',
            'transfer_format'    => bind_misc_get_inline('transfer-format')    ?? '',
            'notify'             => bind_misc_get_inline('notify')             ?? '',
            'max_cache_size'     => bind_misc_get_inline('max-cache-size')     ?? '',
            'cleaning_interval'  => bind_misc_get_inline('cleaning-interval')  ?? '',
            'interface_interval' => bind_misc_get_inline('interface-interval') ?? '',
            'also_notify'        => bind_misc_get_also_notify(),
        ];
        // Strip wrapping quotes from version / hostname / server-id if present.
        foreach (['version', 'hostname', 'server_id'] as $k) {
            $v = (string)$cfg[$k];
            if (preg_match('/^"(.*)"$/', $v, $m)) $cfg[$k] = $m[1];
        }
        return ['ok' => true, 'config' => $cfg];
    },
    'save' => function (array $p, array $u): array {
        $errors  = [];
        $applied = [];

        // Helper for scalar enum/text fields. Each emits exactly one PUT to
        // the agent so a partial failure surfaces the offending key clearly.
        $putScalar = function (string $key, string $val) use (&$errors, &$applied) {
            $r = bind_misc_put_inline($key, $val);
            if ($r['ok']) $applied[] = $key; else $errors[] = $key . ': ' . $r['error'];
        };
        $rejectMeta = function (string $val): bool {
            return (bool)preg_match('/[\x00-\x1f;{}]/', $val);
        };

        $recursion = strtolower(trim((string)($p['recursion'] ?? '')));
        if (in_array($recursion, ['yes', 'no'], true)) $putScalar('recursion', $recursion);

        $dnssec = strtolower(trim((string)($p['dnssec_validation'] ?? '')));
        if (in_array($dnssec, ['auto', 'yes', 'no'], true)) $putScalar('dnssec-validation', $dnssec);

        $tf = strtolower(trim((string)($p['transfer_format'] ?? '')));
        if (in_array($tf, ['many-answers', 'one-answer'], true)) $putScalar('transfer-format', $tf);

        $notify = strtolower(trim((string)($p['notify'] ?? '')));
        if (in_array($notify, ['yes', 'no', 'explicit', 'master-only'], true)) $putScalar('notify', $notify);

        $version = trim((string)($p['version'] ?? ''));
        if ($version !== '') {
            $version = str_replace('"', '', $version);
            if ($rejectMeta($version)) $errors[] = 'version: invalid characters';
            else $putScalar('version', '"' . $version . '"');
        }
        $hostname = trim((string)($p['hostname'] ?? ''));
        if ($hostname !== '') {
            $hostname = str_replace('"', '', $hostname);
            if ($rejectMeta($hostname)) $errors[] = 'hostname: invalid characters';
            else $putScalar('hostname', '"' . $hostname . '"');
        }
        $serverId = trim((string)($p['server_id'] ?? ''));
        if ($serverId !== '') {
            $serverId = str_replace('"', '', $serverId);
            if ($rejectMeta($serverId)) $errors[] = 'server-id: invalid characters';
            else $putScalar('server-id', '"' . $serverId . '"');
        }

        // Cache + interval scalars — BIND accepts plain integers (with units
        // for max-cache-size). We accept e.g. "256M", "100M", "1G", or an
        // integer for the others.
        $cacheSize = trim((string)($p['max_cache_size'] ?? ''));
        if ($cacheSize !== '') {
            if (!preg_match('/^\d+\s*[kKmMgG]?$/', $cacheSize)) {
                $errors[] = 'max-cache-size: expected e.g. 256M, 1G, or integer bytes';
            } else $putScalar('max-cache-size', $cacheSize);
        }
        $cleanInt = trim((string)($p['cleaning_interval'] ?? ''));
        if ($cleanInt !== '') {
            if (!preg_match('/^\d+$/', $cleanInt)) $errors[] = 'cleaning-interval: integer minutes only';
            else $putScalar('cleaning-interval', $cleanInt);
        }
        $ifaceInt = trim((string)($p['interface_interval'] ?? ''));
        if ($ifaceInt !== '') {
            if (!preg_match('/^\d+$/', $ifaceInt)) $errors[] = 'interface-interval: integer minutes only';
            else $putScalar('interface-interval', $ifaceInt);
        }

        // also-notify is a brace-bracketed block — push as a list rather
        // than a scalar. Empty submission == clear the list.
        if (array_key_exists('also_notify', $p)) {
            $raw = (string)$p['also_notify'];
            $list = preg_split('/[\r\n,;\s]+/', $raw) ?: [];
            $list = array_filter(array_map('trim', $list), fn($x) => $x !== '');
            $r = bind_misc_put_also_notify(array_values($list));
            if ($r['ok']) $applied[] = 'also-notify'; else $errors[] = 'also-notify: ' . $r['error'];
        }

        if ($errors) {
            return ['ok' => false, 'error' => implode('; ', $errors), 'applied' => $applied];
        }
        return ['ok' => true, 'applied' => $applied];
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
    'Miscellaneous Options',
    'Global named.conf.options toggles: recursion, version/hostname/server-id hiding, notify/transfer behaviour, cache sizing.',
    $icons['config']
); ?>

<?php bind_phase_card(1,
    'Edit the catch-all options{} stanza. Backed by the same parser as Other Servers / ACLs / Addresses pages.',
    [
        '/api/dns/v1/bind/misc/load (GET)',
        '/api/dns/v1/bind/misc/save (POST)',
    ]
); ?>

<form id="misc-form" onsubmit="event.preventDefault();saveMisc();">
<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Resolver behaviour</span></div>
  <div style="padding:1rem;display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:.75rem;font-size:.85rem">
    <label>Recursion <select id="recursion" class="ec2-input"><option value="">(unchanged)</option><option value="no">no</option><option value="yes">yes</option></select></label>
    <label>DNSSEC validation <select id="dnssec_validation" class="ec2-input"><option value="">(unchanged)</option><option value="auto">auto</option><option value="yes">yes</option><option value="no">no</option></select></label>
    <label>Transfer format <select id="transfer_format" class="ec2-input"><option value="">(unchanged)</option><option value="many-answers">many-answers</option><option value="one-answer">one-answer</option></select></label>
    <label>Notify <select id="notify" class="ec2-input"><option value="">(unchanged)</option><option value="yes">yes</option><option value="explicit">explicit</option><option value="master-only">master-only</option><option value="no">no</option></select></label>
  </div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Identity hiding</span></div>
  <div style="padding:1rem;display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:.75rem;font-size:.85rem">
    <label>version <input type="text" id="version" class="ec2-input" placeholder="hidden"></label>
    <label>hostname <input type="text" id="hostname" class="ec2-input" placeholder="hidden"></label>
    <label>server-id <input type="text" id="server_id" class="ec2-input" placeholder="hostname/value or hostname"></label>
  </div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Cache &amp; intervals</span></div>
  <div style="padding:1rem;display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:.75rem;font-size:.85rem">
    <label>max-cache-size <input type="text" id="max_cache_size" class="ec2-input" placeholder="256M"></label>
    <label>cleaning-interval (min) <input type="number" id="cleaning_interval" class="ec2-input" min="0" max="10080"></label>
    <label>interface-interval (min) <input type="number" id="interface_interval" class="ec2-input" min="0" max="1440"></label>
  </div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>also-notify (extra secondaries)</span></div>
  <div style="padding:1rem">
    <p style="margin:0 0 .4rem;color:var(--text-secondary);font-size:.78rem">One IP per line. Empty submission clears the list.</p>
    <textarea id="also_notify" class="ec2-input" rows="3" placeholder="51.79.158.10&#10;15.204.91.208" style="font-family:var(--mono);font-size:.78rem;width:100%"></textarea>
  </div>
</div>

<button id="btn-save-misc" type="submit" class="ec2-btn ec2-btn-primary">Save</button>
</form>

</main>

<script>
async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false,error:e.message}; }
}

async function loadMisc(){
    const r = await dnsPost('load');
    if (!r || !r.ok){
        alert('Load failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    const c = r.config || {};
    const set = (id, v) => { const el = document.getElementById(id); if (el && v != null) el.value = String(v); };
    set('recursion', c.recursion);
    set('dnssec_validation', c.dnssec_validation);
    set('transfer_format', c.transfer_format);
    set('notify', c.notify);
    set('version', c.version);
    set('hostname', c.hostname);
    set('server_id', c.server_id);
    set('max_cache_size', c.max_cache_size);
    set('cleaning_interval', c.cleaning_interval);
    set('interface_interval', c.interface_interval);
    // also-notify is an array; render one IP per line.
    const ips = Array.isArray(c.also_notify) ? c.also_notify : [];
    document.getElementById('also_notify').value = ips.join('\n');
}

async function saveMisc(){
    const body = {
        recursion: document.getElementById('recursion').value,
        dnssec_validation: document.getElementById('dnssec_validation').value,
        transfer_format: document.getElementById('transfer_format').value,
        notify: document.getElementById('notify').value,
        version: document.getElementById('version').value,
        hostname: document.getElementById('hostname').value,
        server_id: document.getElementById('server_id').value,
        max_cache_size: document.getElementById('max_cache_size').value,
        cleaning_interval: document.getElementById('cleaning_interval').value,
        interface_interval: document.getElementById('interface_interval').value,
        also_notify: document.getElementById('also_notify').value,
    };
    const btn = document.getElementById('btn-save-misc');
    btn.disabled = true;
    const r = await dnsPost('save', body);
    btn.disabled = false;
    if (!r || !r.ok){
        alert('Save failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    alert('Saved keys: ' + ((r.applied || []).join(', ') || '(none changed)'));
    await loadMisc();
}

window.addEventListener('load', loadMisc);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

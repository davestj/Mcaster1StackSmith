<?php
/**
 * BIND9 Zone Defaults — Webmin parity page.
 *
 * Default values applied by the new-zone wizard: SOA timing, NS list, MX,
 * SPF, DMARC. Stored as JSON at /etc/stacksmith/bind-zone-defaults.json
 * via the agent.
 *
 * Phase 1 scaffold — backend wiring lands first in Phase 3.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND Zone Defaults';

require_once __DIR__ . '/app/inc/bind-shared.php';

/**
 * Zone defaults persist to the existing `settings` table (key/value rows)
 * under the single key `bind_zone_defaults` as a JSON blob. This avoids a
 * brand-new migration AND keeps the new-zone wizard portable — the wizard
 * just calls our `load` action and substitutes "{zone}".
 */
const BIND_ZONE_DEFAULTS_KEY = 'bind_zone_defaults';

function bind_zone_defaults_baseline(): array {
    return [
        'default_ttl'      => 3600,
        'contact_email'    => 'hostmaster@mcaster1.net',
        'soa_refresh'      => 86400,
        'soa_retry'        => 7200,
        'soa_expire'       => 3600000,
        'soa_minimum'      => 86400,
        'ns_list'          => ['ns0.mcaster1.net.', 'ns1.mcaster1.net.'],
        'mx_host'          => 'mail.{zone}.',
        'mx_priority'      => 10,
        'mail_a'           => '135.148.27.174',
        'spf_template'     => 'v=spf1 mx a -all',
        'dmarc_template'   => 'v=DMARC1; p=quarantine; rua=mailto:postmaster@{zone}',
    ];
}

function bind_zone_defaults_read(): array {
    try {
        $val = db_scalar(
            "SELECT setting_value FROM settings WHERE setting_key = ?",
            [BIND_ZONE_DEFAULTS_KEY]
        );
    } catch (\Throwable $e) {
        $val = null;
    }
    if (!$val) return bind_zone_defaults_baseline();
    $decoded = json_decode((string)$val, true);
    if (!is_array($decoded)) return bind_zone_defaults_baseline();
    // Merge with baseline so newly-added keys appear without a migration.
    return $decoded + bind_zone_defaults_baseline();
}

function bind_zone_defaults_write(array $cfg): bool {
    $json = json_encode($cfg, JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    try {
        db_run(
            "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            [BIND_ZONE_DEFAULTS_KEY, $json]
        );
        return true;
    } catch (\Throwable $e) {
        return false;
    }
}

bind_handle_ajax([
    'load' => function (array $p, array $u): array {
        return ['ok' => true, 'config' => bind_zone_defaults_read()];
    },
    'save' => function (array $p, array $u): array {
        $cur = bind_zone_defaults_read();
        $next = $cur;

        // Numeric SOA fields — clamp to sane ranges (RFC 1035 wisdom).
        $intRanges = [
            'default_ttl'  => [60, 604800],
            'soa_refresh'  => [3600, 86400 * 7],
            'soa_retry'    => [600, 86400],
            'soa_expire'   => [86400, 86400 * 365],
            'soa_minimum'  => [60, 86400 * 7],
            'mx_priority'  => [0, 65535],
        ];
        foreach ($intRanges as $key => [$lo, $hi]) {
            if (!isset($p[$key])) continue;
            $v = (int)$p[$key];
            if ($v < $lo || $v > $hi) {
                return ['ok' => false, 'error' => "$key out of range ($lo–$hi)"];
            }
            $next[$key] = $v;
        }

        // Hostmaster email — basic shape check.
        if (isset($p['contact_email'])) {
            $em = trim((string)$p['contact_email']);
            if ($em === '' || !filter_var($em, FILTER_VALIDATE_EMAIL)) {
                return ['ok' => false, 'error' => 'invalid contact_email'];
            }
            $next['contact_email'] = $em;
        }

        // NS list — one per line, must end with "." (FQDN).
        if (isset($p['ns_list'])) {
            $raw = $p['ns_list'];
            if (is_string($raw)) $raw = preg_split('/[\r\n,]+/', $raw) ?: [];
            $ns = [];
            foreach ((array)$raw as $n) {
                $n = trim((string)$n);
                if ($n === '') continue;
                if (!preg_match('/^[a-z0-9][a-z0-9\.\-]+\.[a-z]{2,}\.$/i', $n)) {
                    return ['ok' => false, 'error' => 'invalid NS hostname (must be FQDN ending with ".") : ' . $n];
                }
                $ns[] = strtolower($n);
            }
            if (!$ns) return ['ok' => false, 'error' => 'NS list cannot be empty'];
            $next['ns_list'] = $ns;
        }

        // Free-form string fields — reject control chars and quotes.
        $strFields = ['mx_host', 'mail_a', 'spf_template', 'dmarc_template'];
        foreach ($strFields as $key) {
            if (!isset($p[$key])) continue;
            $v = trim((string)$p[$key]);
            if (preg_match('/[\x00-\x1f"]/', $v)) {
                return ['ok' => false, 'error' => "$key contains invalid characters"];
            }
            if (strlen($v) > 1024) {
                return ['ok' => false, 'error' => "$key too long"];
            }
            $next[$key] = $v;
        }
        // mail_a must validate if non-empty.
        if (isset($next['mail_a']) && $next['mail_a'] !== '' && !filter_var($next['mail_a'], FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'error' => 'mail_a must be a valid IP'];
        }

        if (!bind_zone_defaults_write($next)) {
            return ['ok' => false, 'error' => 'could not persist defaults — db write failed'];
        }
        return ['ok' => true, 'config' => $next];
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
    'Zone Defaults',
    'Defaults the new-zone wizard fills in: SOA, NS, MX, SPF, DMARC. The "{zone}" placeholder is substituted at zone-creation time.',
    $icons['new']
); ?>

<?php bind_phase_card(1,
    'Persists wizard defaults to /etc/stacksmith/bind-zone-defaults.json. The bind-zone-new wizard will read these on load.',
    [
        '/api/dns/v1/bind/zone-defaults/load (GET)',
        '/api/dns/v1/bind/zone-defaults/save (POST)',
    ]
); ?>

<form id="zd-form" onsubmit="event.preventDefault();saveDefaults();">
<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>SOA defaults</span></div>
  <div style="padding:1rem;display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:.75rem;font-size:.85rem">
    <label>Default TTL (sec) <input type="number" id="default_ttl" class="ec2-input"></label>
    <label>Hostmaster email <input type="text" id="contact_email" class="ec2-input"></label>
    <label>SOA refresh (sec) <input type="number" id="soa_refresh" class="ec2-input"></label>
    <label>SOA retry (sec) <input type="number" id="soa_retry" class="ec2-input"></label>
    <label>SOA expire (sec) <input type="number" id="soa_expire" class="ec2-input"></label>
    <label>SOA minimum (sec) <input type="number" id="soa_minimum" class="ec2-input"></label>
  </div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>NS, MX, mail A</span></div>
  <div style="padding:1rem;font-size:.85rem">
    <label>NS records (one per line, must end with <code>.</code>)</label>
    <textarea id="ns_list" class="ec2-input" rows="3" disabled style="font-family:var(--mono);font-size:.78rem;width:100%"></textarea>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:.75rem;margin-top:.75rem">
      <label>MX host (use <code>{zone}</code>) <input type="text" id="mx_host" class="ec2-input"></label>
      <label>MX priority <input type="number" id="mx_priority" class="ec2-input"></label>
      <label>mail A target <input type="text" id="mail_a" class="ec2-input"></label>
    </div>
  </div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>SPF / DMARC templates</span></div>
  <div style="padding:1rem;font-size:.85rem">
    <label>SPF default value</label>
    <input type="text" id="spf_template" class="ec2-input">
    <label style="margin-top:.5rem;display:block">DMARC default value</label>
    <input type="text" id="dmarc_template" class="ec2-input">
    <p style="margin-top:.4rem;color:var(--text-secondary)">Use <code>{zone}</code> wherever the zone name should be substituted at creation time.</p>
  </div>
</div>

<button id="btn-save-defaults" class="ec2-btn ec2-btn-primary" type="submit">Save defaults</button>
</form>

</main>

<script>
async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false,error:e.message}; }
}

async function loadDefaults(){
    const r = await dnsPost('load');
    if (!r || !r.ok){
        alert('Load failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    const c = r.config || {};
    const set = (id, v) => { const el = document.getElementById(id); if (el && v != null) el.value = String(v); };
    ['default_ttl','contact_email','soa_refresh','soa_retry','soa_expire','soa_minimum',
     'mx_host','mx_priority','mail_a','spf_template','dmarc_template'].forEach(k => set(k, c[k]));
    const ns = document.getElementById('ns_list');
    if (ns) ns.value = (c.ns_list || []).join('\n');
}

async function saveDefaults(){
    const ids = ['default_ttl','contact_email','soa_refresh','soa_retry','soa_expire','soa_minimum',
                 'mx_host','mx_priority','mail_a','spf_template','dmarc_template','ns_list'];
    const body = {};
    ids.forEach(id => { const el = document.getElementById(id); if (el) body[id] = el.value; });
    const btn = document.getElementById('btn-save-defaults');
    btn.disabled = true;
    const r = await dnsPost('save', body);
    btn.disabled = false;
    if (!r || !r.ok){
        alert('Save failed: ' + ((r && r.error) || 'unknown error'));
        return;
    }
    alert('Zone defaults saved. The new-zone wizard will pick these up on its next render.');
}

window.addEventListener('load', loadDefaults);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

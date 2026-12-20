<?php
/**
 * BIND9 New Zone Wizard — supports 5 zone types + batch import.
 *
 * Types:
 *   - master      : full template-based wizard (apex IP, contact, optional DKIM)
 *   - slave       : type secondary; primaries { <ip> key "<key>"; };
 *   - stub        : type stub;      primaries { <ip> key "<key>"; };
 *   - forward     : type forward;   forwarders { <ip>; ... }; forward only;
 *   - delegation  : NS records appended to a parent zone (no new zone block)
 *
 * Batch: textarea of zone names + radio for type + same per-type fields,
 * loops + reports per-zone success/error.
 *
 * Per feedback_dkim_keys.md: DKIM is generated ONLY for newly-created master
 * zones, never for existing ones. Slave/stub/forward/delegation never touch
 * DKIM.
 */

$page_id = 'cloud-dns';
$page_title = 'New BIND Zone';

require_once __DIR__ . '/app/inc/bind-shared.php';

/**
 * Validate that a string is a list of IPs (one per line or comma-sep).
 * Returns trimmed array on success, [] otherwise.
 */
function bzn_parse_ips(string $raw): array {
    $items = preg_split('/[\s,]+/', trim($raw)) ?: [];
    $out = [];
    foreach ($items as $ip) {
        $ip = trim($ip);
        if ($ip === '') continue;
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return [];
        $out[] = $ip;
    }
    return $out;
}

function bzn_validate_tsig_name(string $name): ?string {
    $name = trim($name);
    if ($name === '') return null;
    if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) return null;
    return $name;
}

/**
 * Render a slave / stub zone block (named.conf.local).
 */
function bzn_render_slave_or_stub(string $type, string $zone, array $masters, ?string $tsig): string {
    $kind = $type === 'stub' ? 'stub' : 'secondary';
    $primaries = [];
    foreach ($masters as $ip) {
        $primaries[] = $tsig
            ? "        " . $ip . " key \"" . $tsig . "\";"
            : "        " . $ip . ";";
    }
    return sprintf(
        "\nzone \"%s\" IN {\n    type %s;\n    file \"/var/cache/bind/db.%s\";\n    primaries {\n%s\n    };\n};\n",
        $zone, $kind, $zone, implode("\n", $primaries)
    );
}

/**
 * Render a forward zone block.
 */
function bzn_render_forward(string $zone, array $forwarders): string {
    $list = [];
    foreach ($forwarders as $ip) $list[] = "        " . $ip . ";";
    return sprintf(
        "\nzone \"%s\" IN {\n    type forward;\n    forward only;\n    forwarders {\n%s\n    };\n};\n",
        $zone, implode("\n", $list)
    );
}

/**
 * Append a zone block via the agent (writes to named.conf.local + reload).
 */
function bzn_append_block(string $block): array {
    $resp = bind_agent('/dns/named-options/append-local', 'POST', [
        'block' => $block,
    ]);
    if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
    if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
    return ['ok' => true, 'data' => $resp];
}

/**
 * Append NS records for delegation to a parent zone, bump serial, reload.
 */
function bzn_append_ns_to_parent(string $parent, string $child_label, array $ns_list): array {
    $vp = bind_validate_path('/etc/bind/zones/db.' . $parent);
    if (!$vp) return ['ok' => false, 'error' => 'invalid parent zone path'];
    $cur = bind_agent('/dns/file?path=' . urlencode($vp));
    if (!is_array($cur) || !isset($cur['content'])) {
        return ['ok' => false, 'error' => 'unable to read parent zone file'];
    }
    $content = (string)$cur['content'];
    $append = "\n; --- delegation: " . $child_label . " ---\n";
    foreach ($ns_list as $ns) {
        $append .= sprintf("%s\tIN\tNS\t%s\n", $child_label, rtrim($ns, '.') . '.');
    }
    $new = rtrim($content, "\n") . $append;
    $resp = bind_agent('/dns/file', 'PUT', [
        'path'        => $vp,
        'content'     => $new,
        'bump_serial' => true,
        'reload'      => true,
        'zone'        => $parent,
    ]);
    if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
    if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
    return ['ok' => true, 'data' => $resp];
}

/**
 * Run a single zone create for any of the 5 types. Returns
 *   ['ok'=>bool, 'error'=>?string, 'data'=>array]
 */
function bzn_create_one(string $type, array $p): array {
    $zone = bind_validate_zone((string)($p['domain'] ?? ''));
    if (!$zone) return ['ok' => false, 'error' => 'invalid domain'];

    switch ($type) {
        case 'master': {
            $apex_ip     = trim((string)($p['apex_ip'] ?? '15.204.91.208'));
            $admin_email = trim((string)($p['admin_email'] ?? 'davestj@gmail.com'));
            $gen_dkim    = !empty($p['gen_dkim']);
            if (!filter_var($apex_ip, FILTER_VALIDATE_IP)) return ['ok' => false, 'error' => 'invalid apex IP'];
            if (!filter_var($admin_email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'invalid admin email'];
            $resp = bind_agent('/dns/zone/wizard', 'POST', [
                'domain'      => $zone,
                'apex_ip'     => $apex_ip,
                'admin_email' => $admin_email,
                'gen_dkim'    => $gen_dkim,
            ]);
            if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
            if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
            return ['ok' => true, 'data' => $resp];
        }

        case 'slave':
        case 'stub': {
            $masters = bzn_parse_ips((string)($p['masters'] ?? ''));
            if (!$masters) return ['ok' => false, 'error' => 'one or more master IPs required'];
            $tsig = null;
            if (!empty($p['tsig_key'])) {
                $tsig = bzn_validate_tsig_name((string)$p['tsig_key']);
                if (!$tsig) return ['ok' => false, 'error' => 'invalid TSIG key name'];
            }
            $block = bzn_render_slave_or_stub($type, $zone, $masters, $tsig);
            return bzn_append_block($block);
        }

        case 'forward': {
            $fwd = bzn_parse_ips((string)($p['forwarders'] ?? ''));
            if (!$fwd) return ['ok' => false, 'error' => 'one or more forwarder IPs required'];
            $block = bzn_render_forward($zone, $fwd);
            return bzn_append_block($block);
        }

        case 'delegation': {
            $parent = bind_validate_zone((string)($p['parent'] ?? ''));
            if (!$parent) return ['ok' => false, 'error' => 'invalid parent zone'];
            $child_label = trim((string)($p['child_label'] ?? ''));
            if (!preg_match('/^[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?$/', $child_label)) {
                return ['ok' => false, 'error' => 'invalid child label'];
            }
            $ns_raw = preg_split('/[\s,]+/', trim((string)($p['ns_list'] ?? ''))) ?: [];
            $ns_list = [];
            foreach ($ns_raw as $ns) {
                $ns = strtolower(trim($ns, ". \t"));
                if ($ns === '') continue;
                if (!preg_match('/^[a-z0-9][a-z0-9\.\-]+\.[a-z]{2,}$/', $ns)) {
                    return ['ok' => false, 'error' => 'invalid nameserver: ' . $ns];
                }
                $ns_list[] = $ns;
            }
            if (!$ns_list) return ['ok' => false, 'error' => 'one or more NS hostnames required'];
            return bzn_append_ns_to_parent($parent, $child_label, $ns_list);
        }
    }
    return ['ok' => false, 'error' => 'unknown zone type: ' . $type];
}

bind_handle_ajax([
    'tsig_keys' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/tsig/list');
        $keys = [];
        if (is_array($resp) && isset($resp['keys']) && is_array($resp['keys'])) {
            foreach ($resp['keys'] as $k) {
                if (isset($k['name'])) $keys[] = ['name' => $k['name'], 'algorithm' => $k['algorithm'] ?? ''];
            }
        }
        return ['ok' => true, 'keys' => $keys];
    },

    'zones' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/zones');
        $zones = [];
        if (is_array($resp) && isset($resp['zones']) && is_array($resp['zones'])) {
            foreach ($resp['zones'] as $z) {
                if (isset($z['domain'])) $zones[] = $z['domain'];
            }
        }
        return ['ok' => true, 'zones' => $zones];
    },

    'create' => function (array $p, array $u): array {
        $type = (string)($p['zone_type'] ?? 'master');
        if (!in_array($type, ['master', 'slave', 'stub', 'forward', 'delegation'], true)) {
            return ['ok' => false, 'error' => 'invalid zone type'];
        }
        $r = bzn_create_one($type, $p);
        return $r;
    },

    'poll_ns1' => function (array $p, array $u): array {
        $domain = bind_validate_zone((string)($p['domain'] ?? ''));
        if (!$domain) return ['ok' => false, 'error' => 'invalid domain'];
        $resp = bind_agent('/dns/serial-check?zone=' . urlencode($domain));
        return ['ok' => true, 'data' => $resp];
    },

    'batch' => function (array $p, array $u): array {
        $type = (string)($p['zone_type'] ?? 'master');
        if (!in_array($type, ['master', 'slave', 'stub', 'forward', 'delegation'], true)) {
            return ['ok' => false, 'error' => 'invalid zone type'];
        }
        $raw = (string)($p['zones'] ?? '');
        $items = preg_split('/[\r\n,]+/', $raw) ?: [];
        $results = [];
        foreach ($items as $z) {
            $z = strtolower(trim($z));
            if ($z === '') continue;
            $cp = $p;
            $cp['domain'] = $z;
            $r = bzn_create_one($type, $cp);
            $results[] = [
                'domain' => $z,
                'ok'     => !empty($r['ok']),
                'error'  => $r['error'] ?? null,
            ];
        }
        return ['ok' => true, 'results' => $results];
    },
]);

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:980px;margin:0 auto">

<?php bind_page_header(
    'New BIND Zone',
    'Create a master, slave, stub, forward, or delegation zone — single or batch.',
    $icons['new']
); ?>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Zone Type</span></div>
  <div style="padding:.85rem 1rem;display:flex;flex-wrap:wrap;gap:.6rem">
    <label><input type="radio" name="zt" value="master" checked onchange="setZoneType(this.value)"> Master (primary)</label>
    <label><input type="radio" name="zt" value="slave" onchange="setZoneType(this.value)"> Slave (secondary)</label>
    <label><input type="radio" name="zt" value="stub" onchange="setZoneType(this.value)"> Stub</label>
    <label><input type="radio" name="zt" value="forward" onchange="setZoneType(this.value)"> Forward</label>
    <label><input type="radio" name="zt" value="delegation" onchange="setZoneType(this.value)"> Delegation</label>
    <label style="margin-left:auto"><input type="checkbox" id="batch-toggle" onchange="toggleBatch(this.checked)"> Batch import</label>
  </div>
</div>

<!-- Single — form per type -->
<div class="card" id="single-card" style="margin-bottom:1rem">
  <div class="card-header"><span>Zone Definition</span></div>
  <div style="padding:1rem">
    <form id="wiz" onsubmit="event.preventDefault();runWizard()">
      <!-- Domain (all types) -->
      <div class="ec2-form-row" id="row-domain">
        <label>Domain Name</label>
        <input type="text" id="wz-domain" class="ec2-input" required placeholder="bthlradio.com">
      </div>

      <!-- Master fields -->
      <div id="fields-master">
        <div class="ec2-form-row-3">
          <div>
            <label>Apex A Record</label>
            <input type="text" id="wz-apex" class="ec2-input" value="15.204.91.208">
          </div>
          <div>
            <label>Admin Email Contact</label>
            <input type="email" id="wz-email" class="ec2-input" value="davestj@gmail.com">
          </div>
          <div>
            <label>Generate DKIM</label>
            <select id="wz-dkim" class="ec2-input">
              <option value="1" selected>Yes (recommended)</option>
              <option value="0">No</option>
            </select>
          </div>
        </div>
      </div>

      <!-- Slave / Stub fields -->
      <div id="fields-slave-stub" style="display:none">
        <div class="ec2-form-row">
          <label>Master IPs (one per line)</label>
          <textarea id="wz-masters" class="ec2-input" rows="3" placeholder="15.204.91.208&#10;135.148.27.174"></textarea>
        </div>
        <div class="ec2-form-row" id="row-tsig">
          <label>TSIG Key (optional)</label>
          <select id="wz-tsig" class="ec2-input"><option value="">— none —</option></select>
        </div>
      </div>

      <!-- Forward fields -->
      <div id="fields-forward" style="display:none">
        <div class="ec2-form-row">
          <label>Forwarder IPs (one per line)</label>
          <textarea id="wz-forwarders" class="ec2-input" rows="3" placeholder="1.1.1.1&#10;9.9.9.9"></textarea>
        </div>
      </div>

      <!-- Delegation fields -->
      <div id="fields-delegation" style="display:none">
        <div class="ec2-form-row-3">
          <div>
            <label>Parent Zone</label>
            <select id="wz-parent" class="ec2-input"><option value="">Loading…</option></select>
          </div>
          <div>
            <label>Child Label</label>
            <input type="text" id="wz-child" class="ec2-input" placeholder="sub">
          </div>
          <div>
            <label>NS Hostnames (one per line)</label>
            <textarea id="wz-ns" class="ec2-input" rows="2" placeholder="ns1.example.com&#10;ns2.example.com"></textarea>
          </div>
        </div>
        <p style="font-size:.78rem;color:var(--text-secondary);margin:.4rem 0 0">
          For delegation, the <strong>Domain Name</strong> field above is unused — the wizard appends NS records to the parent zone for the chosen child label.
        </p>
      </div>

      <div class="ec2-form-actions" style="margin-top:1rem">
        <button class="ec2-btn ec2-btn-primary" type="submit">Create Zone</button>
        <a class="ec2-btn" href="/bind-zones.php">Cancel</a>
      </div>
    </form>
  </div>
</div>

<!-- Batch import -->
<div class="card" id="batch-card" style="display:none;margin-bottom:1rem">
  <div class="card-header"><span>Batch Import</span></div>
  <div style="padding:1rem">
    <form id="batch-form" onsubmit="event.preventDefault();runBatch()">
      <div class="ec2-form-row">
        <label>Zone Names (one per line)</label>
        <textarea id="bz-zones" class="ec2-input" rows="6" placeholder="example1.com&#10;example2.com&#10;example3.org" required></textarea>
      </div>
      <p style="font-size:.78rem;color:var(--text-secondary);margin:.25rem 0 .65rem">
        Per-type fields above apply to <strong>every</strong> zone in the list.
      </p>
      <div class="ec2-form-actions">
        <button type="submit" class="ec2-btn ec2-btn-primary">Run Batch</button>
      </div>
    </form>
    <div id="batch-results" style="margin-top:1rem;font-size:.85rem"></div>
  </div>
</div>

<!-- Progress (single master only) -->
<div class="card" id="progress-card" style="display:none;margin-bottom:1rem">
  <div class="card-header"><span>Progress</span></div>
  <ol id="steps" style="margin:0;padding:1rem 1.5rem;font-size:.85rem;line-height:1.7">
    <li id="s-render">Render zone file from template</li>
    <li id="s-append">Append zone block to named.conf.local</li>
    <li id="s-dkim">Generate DKIM key + install</li>
    <li id="s-dkim-rec">Insert DKIM TXT record into zone</li>
    <li id="s-check">named-checkconf + named-checkzone</li>
    <li id="s-reload">rndc reload</li>
    <li id="s-axfr">Wait for AXFR propagation to ns1</li>
  </ol>
  <pre id="wiz-out" style="margin:0;padding:.75rem;font-size:.76rem;max-height:280px;overflow:auto;background:var(--bg-accent);border-top:1px solid var(--border-light)"></pre>
</div>

<div class="card" id="success-card" style="display:none">
  <div class="card-header"><span>Zone Ready</span></div>
  <div style="padding:1rem">
    <p>Zone created and serving.</p>
    <div id="success-actions" style="display:flex;gap:.5rem;margin-top:.75rem"></div>
  </div>
</div>

</main>

<script>
let CURRENT_TYPE = 'master';

async function dnsPost(action, body){
    const fd = new FormData();
    fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try {
        const r = await fetch(window.location.pathname, { method:'POST', body:fd, credentials:'same-origin' });
        return await r.json();
    } catch (e) { return { ok:false, error:e.message }; }
}

function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

function setZoneType(t){
    CURRENT_TYPE = t;
    document.getElementById('fields-master').style.display     = (t === 'master') ? '' : 'none';
    document.getElementById('fields-slave-stub').style.display = (t === 'slave' || t === 'stub') ? '' : 'none';
    document.getElementById('fields-forward').style.display    = (t === 'forward') ? '' : 'none';
    document.getElementById('fields-delegation').style.display = (t === 'delegation') ? '' : 'none';
    document.getElementById('row-domain').style.display        = (t === 'delegation') ? 'none' : '';
    if (t === 'slave' || t === 'stub') loadTsigKeys();
    if (t === 'delegation')             loadParentZones();
}

function toggleBatch(on){
    document.getElementById('batch-card').style.display  = on ? '' : 'none';
    document.getElementById('single-card').style.display = on ? 'none' : '';
}

async function loadTsigKeys(){
    const sel = document.getElementById('wz-tsig');
    if (sel.dataset.loaded === '1') return;
    const r = await dnsPost('tsig_keys');
    sel.innerHTML = '<option value="">— none —</option>';
    (r.keys || []).forEach(k => {
        const opt = document.createElement('option');
        opt.value = k.name; opt.textContent = k.name + (k.algorithm ? ' (' + k.algorithm + ')' : '');
        sel.appendChild(opt);
    });
    sel.dataset.loaded = '1';
}

async function loadParentZones(){
    const sel = document.getElementById('wz-parent');
    if (sel.dataset.loaded === '1') return;
    const r = await dnsPost('zones');
    sel.innerHTML = '<option value="">— select parent —</option>';
    (r.zones || []).forEach(z => {
        const opt = document.createElement('option');
        opt.value = z; opt.textContent = z;
        sel.appendChild(opt);
    });
    sel.dataset.loaded = '1';
}

function setStep(id, state){
    const el = document.getElementById(id);
    if (!el) return;
    el.style.color = state === 'ok' ? 'var(--green, #047857)'
                  : state === 'fail' ? 'var(--red, #b91c1c)'
                  : state === 'run' ? 'var(--mcaster-blue, #2563eb)'
                  : '';
    el.style.fontWeight = state === 'run' ? '700' : '';
    const prefix = state === 'ok' ? 'OK ' : state === 'fail' ? 'X ' : state === 'run' ? '... ' : '';
    el.dataset.label = el.dataset.label || el.textContent;
    el.textContent = prefix + el.dataset.label;
}

function collectFields(){
    const t = CURRENT_TYPE;
    const out = { zone_type: t, domain: (document.getElementById('wz-domain').value || '').trim().toLowerCase() };
    if (t === 'master') {
        out.apex_ip     = document.getElementById('wz-apex').value.trim();
        out.admin_email = document.getElementById('wz-email').value.trim();
        out.gen_dkim    = (document.getElementById('wz-dkim').value === '1') ? '1' : '';
    } else if (t === 'slave' || t === 'stub') {
        out.masters  = document.getElementById('wz-masters').value;
        out.tsig_key = document.getElementById('wz-tsig').value;
    } else if (t === 'forward') {
        out.forwarders = document.getElementById('wz-forwarders').value;
    } else if (t === 'delegation') {
        out.parent      = document.getElementById('wz-parent').value;
        out.child_label = document.getElementById('wz-child').value.trim().toLowerCase();
        out.ns_list     = document.getElementById('wz-ns').value;
    }
    return out;
}

async function runWizard(){
    const body = collectFields();
    if (CURRENT_TYPE !== 'delegation' && !body.domain){ alert('Enter a domain'); return; }

    document.getElementById('progress-card').style.display = (CURRENT_TYPE === 'master') ? '' : 'none';
    document.getElementById('success-card').style.display = 'none';
    if (CURRENT_TYPE === 'master') {
        ['s-render','s-append','s-dkim','s-dkim-rec','s-check','s-reload','s-axfr'].forEach(id => setStep(id, 'run'));
        document.getElementById('wiz-out').textContent = 'Submitting wizard...';
    }

    const r = await dnsPost('create', body);
    const d = r.data || r;
    if (CURRENT_TYPE === 'master') {
        document.getElementById('wiz-out').textContent = JSON.stringify(d, null, 2);
        const steps = (d.steps && typeof d.steps === 'object') ? d.steps : {};
        [['s-render','render'],['s-append','append'],['s-dkim','dkim'],['s-dkim-rec','dkim_record'],['s-check','check'],['s-reload','reload']].forEach(([id, key]) => {
            const v = steps[key];
            setStep(id, v === true ? 'ok' : v === false ? 'fail' : 'ok');
        });

        if (!r.ok || d.error){
            setStep('s-axfr', 'fail');
            return;
        }
        setStep('s-axfr', 'run');
        let synced = false;
        for (let i = 0; i < 20 && !synced; i++){
            await new Promise(res => setTimeout(res, 3000));
            const p = await dnsPost('poll_ns1', { domain: body.domain });
            const pd = p.data || {};
            const arr = pd.zones || (pd.domain ? [pd] : []);
            const entry = Array.isArray(arr) ? arr.find(e => e.domain === body.domain) : null;
            if (entry && entry.in_sync){ synced = true; break; }
        }
        setStep('s-axfr', synced ? 'ok' : 'fail');
    }

    if (!r.ok) {
        alert('Error: ' + (r.error || 'unknown'));
        return;
    }

    document.getElementById('success-card').style.display = '';
    const acts = document.getElementById('success-actions');
    acts.innerHTML = '';
    if (CURRENT_TYPE !== 'delegation' && body.domain) {
        acts.innerHTML =
            '<a class="ec2-btn ec2-btn-primary" href="/bind-zone-editor.php?zone=' + encodeURIComponent(body.domain) + '">Open Zone Editor</a>'
          + ' <a class="ec2-btn" href="/bind-zones.php">All Zones</a>'
          + ' <a class="ec2-btn" href="/bind-dnssec.php?zone=' + encodeURIComponent(body.domain) + '">Enable DNSSEC</a>';
    } else {
        acts.innerHTML = '<a class="ec2-btn" href="/bind-zones.php">All Zones</a>';
    }
}

async function runBatch(){
    const body = collectFields();
    body.zones = document.getElementById('bz-zones').value;
    delete body.domain;
    document.getElementById('batch-results').innerHTML = '<em>Running…</em>';
    const r = await dnsPost('batch', body);
    if (!r.ok) {
        document.getElementById('batch-results').innerHTML = '<p style="color:var(--red)">' + esc(r.error || 'failed') + '</p>';
        return;
    }
    const rows = (r.results || []).map(x => {
        const ok = x.ok ? '<span style="color:var(--green)">OK</span>' : '<span style="color:var(--red)">FAIL</span>';
        const err = x.error ? esc(x.error) : '';
        return '<tr><td style="padding:.25rem .5rem;font-family:var(--mono);font-size:.8rem">' + esc(x.domain) + '</td><td style="padding:.25rem .5rem">' + ok + '</td><td style="padding:.25rem .5rem;color:var(--text-secondary);font-size:.78rem">' + err + '</td></tr>';
    }).join('');
    document.getElementById('batch-results').innerHTML =
        '<table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left;padding:.25rem .5rem">Zone</th><th style="text-align:left;padding:.25rem .5rem">Status</th><th style="text-align:left;padding:.25rem .5rem">Detail</th></tr></thead><tbody>'
        + rows + '</tbody></table>';
}

// Init
setZoneType('master');
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

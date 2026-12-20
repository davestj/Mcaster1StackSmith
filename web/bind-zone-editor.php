<?php
/**
 * BIND9 Zone File Editor — edit /etc/bind/zones/db.<zone> in-browser.
 *
 * Phase 2 wiring complete. New backend endpoints invoked via the public
 * agent: /dns/file (GET, PUT) and /dns/checkzone (GET) — see
 * agent-public/dns_files.go.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND Zone Editor';

require_once __DIR__ . '/app/inc/bind-shared.php';

bind_handle_ajax([
    'load' => function (array $p, array $u): array {
        $zone = bind_validate_zone($p['zone'] ?? '');
        if (!$zone) return ['ok' => false, 'error' => 'invalid zone'];
        $path = '/etc/bind/zones/db.' . $zone;
        $vp = bind_validate_path($path);
        if (!$vp) return ['ok' => false, 'error' => 'invalid path'];
        $resp = bind_agent('/dns/file?path=' . urlencode($vp));
        return ['ok' => true, 'path' => $vp, 'data' => $resp];
    },
    'save' => function (array $p, array $u): array {
        $zone = bind_validate_zone($p['zone'] ?? '');
        if (!$zone) return ['ok' => false, 'error' => 'invalid zone'];
        $path = '/etc/bind/zones/db.' . $zone;
        $vp = bind_validate_path($path);
        if (!$vp) return ['ok' => false, 'error' => 'invalid path'];
        $content = (string)($p['content'] ?? '');
        if ($content === '') return ['ok' => false, 'error' => 'empty content'];
        $bumpSerial = !empty($p['bump_serial']);
        $reload     = !empty($p['reload']);
        $body = ['path' => $vp, 'content' => $content, 'bump_serial' => $bumpSerial, 'reload' => $reload, 'zone' => $zone];
        $resp = bind_agent('/dns/file', 'PUT', $body);
        return ['ok' => true, 'data' => $resp];
    },
    'validate' => function (array $p, array $u): array {
        $zone = bind_validate_zone($p['zone'] ?? '');
        if (!$zone) return ['ok' => false, 'error' => 'invalid zone'];
        $path = '/etc/bind/zones/db.' . $zone;
        $vp = bind_validate_path($path);
        if (!$vp) return ['ok' => false, 'error' => 'invalid path'];
        $resp = bind_agent('/dns/checkzone?zone=' . urlencode($zone) . '&path=' . urlencode($vp));
        return ['ok' => true, 'data' => $resp];
    },
    'reload' => function (array $p, array $u): array {
        $zone = bind_validate_zone($p['zone'] ?? '');
        $body = $zone ? ['zone' => $zone] : [];
        $resp = bind_agent('/dns/reload', 'POST', $body);
        return ['ok' => true, 'data' => $resp];
    },
    'backups' => function (array $p, array $u): array {
        $zone = bind_validate_zone($p['zone'] ?? '');
        if (!$zone) return ['ok' => false, 'error' => 'invalid zone'];
        $path = '/etc/bind/zones/db.' . $zone;
        $vp = bind_validate_path($path);
        if (!$vp) return ['ok' => false, 'error' => 'invalid path'];
        $resp = bind_agent('/dns/file/backups?path=' . urlencode($vp));
        return ['ok' => true, 'data' => $resp];
    },
    'restore' => function (array $p, array $u): array {
        $zone = bind_validate_zone($p['zone'] ?? '');
        $backup = (string)($p['backup'] ?? '');
        $vp = bind_validate_path($backup);
        if (!$vp) return ['ok' => false, 'error' => 'invalid backup path'];
        if (!str_contains($vp, '.bak.')) return ['ok' => false, 'error' => 'not a backup file'];
        $resp = bind_agent('/dns/file/restore', 'POST', ['backup' => $vp, 'zone' => $zone]);
        return ['ok' => true, 'data' => $resp];
    },
    /**
     * Append a structured record line to db.<zone>. The record line is
     * built server-side from validated fields so the textarea+commit path
     * still owns named-checkzone preflight.
     */
    'add_record' => function (array $p, array $u): array {
        $zone = bind_validate_zone($p['zone'] ?? '');
        if (!$zone) return ['ok' => false, 'error' => 'invalid zone'];
        $path = '/etc/bind/zones/db.' . $zone;
        $vp = bind_validate_path($path);
        if (!$vp) return ['ok' => false, 'error' => 'invalid path'];
        $type = strtoupper(trim((string)($p['rtype'] ?? '')));
        $line = bze_build_record_line($type, $p);
        if ($line === null) return ['ok' => false, 'error' => 'invalid record fields for type ' . $type];

        $cur = bind_agent('/dns/file?path=' . urlencode($vp));
        if (!is_array($cur) || !isset($cur['content'])) {
            return ['ok' => false, 'error' => 'unable to read zone file'];
        }
        $new = rtrim((string)$cur['content'], "\n") . "\n" . $line . "\n";
        $resp = bind_agent('/dns/file', 'PUT', [
            'path'        => $vp,
            'content'     => $new,
            'bump_serial' => !empty($p['bump_serial']),
            'reload'      => !empty($p['reload']),
            'zone'        => $zone,
        ]);
        return ['ok' => true, 'line' => $line, 'data' => $resp];
    },
    /**
     * TLSA "Auto-pin from current cert" — fetch the cert chain via the
     * agent's /ssl/probe endpoint (validated host:port) and compute
     * sha256(SubjectPublicKeyInfo).
     */
    'tlsa_pin' => function (array $p, array $u): array {
        $host = strtolower(trim((string)($p['host'] ?? '')));
        $port = (int)($p['port'] ?? 443);
        if (!preg_match('/^[a-z0-9][a-z0-9\.\-]+\.[a-z]{2,}$/', $host)) {
            return ['ok' => false, 'error' => 'invalid host'];
        }
        if ($port < 1 || $port > 65535) return ['ok' => false, 'error' => 'invalid port'];
        $resp = bind_agent('/ssl/probe?host=' . urlencode($host) . '&port=' . $port);
        if (!is_array($resp)) return ['ok' => false, 'error' => 'agent unreachable'];
        if (isset($resp['error'])) return ['ok' => false, 'error' => (string)$resp['error']];
        return ['ok' => true,
            'spki_sha256' => $resp['spki_sha256'] ?? null,
            'cert_sha256' => $resp['cert_sha256'] ?? null];
    },
]);

/**
 * Build a single canonical zone-file record line from validated fields.
 * Returns null if validation fails. The agent's named-checkzone preflight
 * is the authoritative final gate.
 */
function bze_build_record_line(string $type, array $p): ?string {
    $name = trim((string)($p['rname'] ?? '@'));
    if ($name === '') $name = '@';
    if ($name !== '@' && !preg_match('/^[A-Za-z0-9_*][A-Za-z0-9_\.\-]*$/', $name)) return null;
    $ttl = (int)($p['rttl'] ?? 0);
    $ttl_str = ($ttl > 0 && $ttl <= 2147483647) ? ($ttl . ' ') : '';

    switch ($type) {
        case 'A': {
            $ip = trim((string)($p['target'] ?? ''));
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return null;
            return sprintf('%s %sIN A %s', $name, $ttl_str, $ip);
        }
        case 'AAAA': {
            $ip = trim((string)($p['target'] ?? ''));
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) return null;
            return sprintf('%s %sIN AAAA %s', $name, $ttl_str, $ip);
        }
        case 'CNAME':
        case 'NS':
        case 'PTR': {
            $tgt = strtolower(trim((string)($p['target'] ?? ''), ". \t"));
            if ($tgt === '' || !preg_match('/^[a-z0-9_][a-z0-9_\.\-]*$/i', $tgt)) return null;
            return sprintf('%s %sIN %s %s.', $name, $ttl_str, $type, $tgt);
        }
        case 'MX': {
            $prio = (int)($p['priority'] ?? 10);
            $tgt  = strtolower(trim((string)($p['target'] ?? ''), ". \t"));
            if ($prio < 0 || $prio > 65535) return null;
            if (!preg_match('/^[a-z0-9_][a-z0-9_\.\-]*$/i', $tgt)) return null;
            return sprintf('%s %sIN MX %d %s.', $name, $ttl_str, $prio, $tgt);
        }
        case 'TXT': {
            $val = (string)($p['target'] ?? '');
            // Forbid embedded double-quote / control chars.
            if ($val === '' || strlen($val) > 4096) return null;
            if (preg_match('/[\x00-\x1f"]/', $val)) return null;
            // Split into 255-char chunks per RFC 1035.
            $chunks = str_split($val, 255);
            $quoted = '"' . implode('" "', $chunks) . '"';
            return sprintf('%s %sIN TXT %s', $name, $ttl_str, $quoted);
        }
        case 'SRV': {
            $prio = (int)($p['priority'] ?? 0);
            $weight = (int)($p['weight'] ?? 0);
            $port = (int)($p['port'] ?? 0);
            $tgt = strtolower(trim((string)($p['target'] ?? ''), ". \t"));
            if ($prio < 0 || $weight < 0 || $port <= 0 || $port > 65535) return null;
            if (!preg_match('/^[a-z0-9_][a-z0-9_\.\-]*$/i', $tgt)) return null;
            return sprintf('%s %sIN SRV %d %d %d %s.', $name, $ttl_str, $prio, $weight, $port, $tgt);
        }
        case 'CAA': {
            $flags = (int)($p['flags'] ?? 0);
            $tag = trim((string)($p['tag'] ?? ''));
            $val = (string)($p['target'] ?? '');
            if ($flags < 0 || $flags > 255) return null;
            if (!in_array($tag, ['issue', 'issuewild', 'iodef', 'contactemail', 'contactphone'], true)) return null;
            if (preg_match('/[\x00-\x1f"]/', $val)) return null;
            return sprintf('%s %sIN CAA %d %s "%s"', $name, $ttl_str, $flags, $tag, $val);
        }
        case 'HTTPS':
        case 'SVCB': {
            $prio = (int)($p['priority'] ?? 1);
            $tgt = strtolower(trim((string)($p['target'] ?? ''), ". \t"));
            if ($tgt === '.' || $tgt === '') $tgt = '';
            if ($tgt !== '' && !preg_match('/^[a-z0-9_][a-z0-9_\.\-]*$/i', $tgt)) return null;
            $params = [];
            if (!empty($p['svc_alpn'])) {
                $alpn = preg_replace('/[^a-z0-9,h\-]/i', '', (string)$p['svc_alpn']);
                if ($alpn !== '') $params[] = 'alpn=' . $alpn;
            }
            if (!empty($p['svc_port'])) {
                $sp = (int)$p['svc_port'];
                if ($sp > 0 && $sp < 65536) $params[] = 'port=' . $sp;
            }
            if (!empty($p['svc_ipv4'])) {
                $ips = preg_split('/[\s,]+/', (string)$p['svc_ipv4']) ?: [];
                $okIps = [];
                foreach ($ips as $i) if (filter_var($i, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $okIps[] = $i;
                if ($okIps) $params[] = 'ipv4hint=' . implode(',', $okIps);
            }
            if (!empty($p['svc_ipv6'])) {
                $ips = preg_split('/[\s,]+/', (string)$p['svc_ipv6']) ?: [];
                $okIps = [];
                foreach ($ips as $i) if (filter_var($i, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) $okIps[] = $i;
                if ($okIps) $params[] = 'ipv6hint=' . implode(',', $okIps);
            }
            $tgt_out = $tgt === '' ? '.' : ($tgt . '.');
            return sprintf('%s %sIN %s %d %s%s', $name, $ttl_str, $type, $prio, $tgt_out,
                $params ? ' ' . implode(' ', $params) : '');
        }
        case 'TLSA': {
            $tlsa_port = (int)($p['tlsa_port'] ?? 0);
            $tlsa_proto = strtolower(trim((string)($p['tlsa_proto'] ?? 'tcp')));
            $tlsa_host = strtolower(trim((string)($p['tlsa_host'] ?? '')));
            $usage = (int)($p['tlsa_usage'] ?? 3);
            $selector = (int)($p['tlsa_selector'] ?? 1);
            $mtype = (int)($p['tlsa_mtype'] ?? 1);
            $cert = preg_replace('/[^A-Fa-f0-9]/', '', (string)($p['target'] ?? ''));
            if ($tlsa_port <= 0 || $tlsa_port > 65535) return null;
            if (!in_array($tlsa_proto, ['tcp','udp','sctp'], true)) return null;
            if ($usage < 0 || $usage > 3 || $selector < 0 || $selector > 1 || $mtype < 0 || $mtype > 2) return null;
            if (!preg_match('/^[A-F0-9]+$/', $cert)) return null;
            // Synthesize the owner _<port>._<proto>.<host> if user didn't.
            $owner = $name;
            if (!preg_match('/^_\d+\._/', $owner)) {
                $owner = sprintf('_%d._%s%s', $tlsa_port, $tlsa_proto,
                    $tlsa_host !== '' ? ('.' . $tlsa_host) : '');
            }
            return sprintf('%s %sIN TLSA %d %d %d %s', $owner, $ttl_str, $usage, $selector, $mtype, $cert);
        }
        case 'SOA': {
            $mname = strtolower(trim((string)($p['soa_mname'] ?? ''), ". \t"));
            $rname = strtolower(trim((string)($p['soa_rname'] ?? ''), ". \t"));
            $serial = (int)($p['soa_serial'] ?? 0);
            $ref = (int)($p['soa_refresh'] ?? 0);
            $ret = (int)($p['soa_retry'] ?? 0);
            $exp = (int)($p['soa_expire'] ?? 0);
            $min = (int)($p['soa_minimum'] ?? 0);
            if ($mname === '' || $rname === '') return null;
            return sprintf('@ IN SOA %s. %s. ( %d %d %d %d %d )',
                $mname, $rname, $serial, $ref, $ret, $exp, $min);
        }
        case 'SSHFP': {
            $algo = (int)($p['sshfp_algo'] ?? 0);
            $fpt = (int)($p['sshfp_fp_type'] ?? 0);
            $fp = preg_replace('/[^A-Fa-f0-9]/', '', (string)($p['target'] ?? ''));
            if (!in_array($algo, [1,2,3,4], true)) return null;
            if (!in_array($fpt, [1,2], true)) return null;
            if ($fp === '') return null;
            return sprintf('%s %sIN SSHFP %d %d %s', $name, $ttl_str, $algo, $fpt, $fp);
        }
        case 'CDS':
        case 'DS': {
            $tag = (int)($p['ds_keytag'] ?? 0);
            $algo = (int)($p['ds_algo'] ?? 0);
            $dt = (int)($p['ds_digest_type'] ?? 1);
            $digest = preg_replace('/[^A-Fa-f0-9]/', '', (string)($p['target'] ?? ''));
            if ($tag < 0 || $tag > 65535 || $algo < 0 || $algo > 255) return null;
            if (!in_array($dt, [1,2,4], true)) return null;
            if ($digest === '') return null;
            return sprintf('%s %sIN %s %d %d %d %s', $name, $ttl_str, $type, $tag, $algo, $dt, $digest);
        }
        case 'CDNSKEY':
        case 'DNSKEY': {
            $flags = (int)($p['dnskey_flags'] ?? 257);
            $proto = (int)($p['dnskey_protocol'] ?? 3);
            $algo = (int)($p['dnskey_algo'] ?? 8);
            $key = preg_replace('/\s+/', '', (string)($p['target'] ?? ''));
            if ($flags < 0 || $flags > 65535 || $proto !== 3 || $algo < 0 || $algo > 255) return null;
            if ($key === '' || !preg_match('#^[A-Za-z0-9+/=]+$#', $key)) return null;
            return sprintf('%s %sIN %s %d %d %d %s', $name, $ttl_str, $type, $flags, $proto, $algo, $key);
        }
    }
    return null;
}

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();
$zone = isset($_GET['zone']) ? (string)$_GET['zone'] : '';
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<?php bind_page_header(
    'Zone File Editor',
    'Edit /etc/bind/zones/db.<zone>. Validate runs named-checkzone. Save bumps the SOA serial and triggers rndc reload.',
    $icons['editor']
); ?>

<!-- ====================================================================
     Structured Record Add Panel — 18 RR types
     Submits via add_record (line built server-side, named-checkzone gates)
     ==================================================================== -->
<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>Add Record (structured)</span>
    <select id="rec-type" class="ec2-input" style="width:auto;font-size:.78rem" onchange="renderRecForm()">
      <option value="A">A</option><option value="AAAA">AAAA</option>
      <option value="CNAME">CNAME</option><option value="MX">MX</option>
      <option value="TXT">TXT</option><option value="SRV">SRV</option>
      <option value="CAA">CAA</option><option value="NS">NS</option>
      <option value="HTTPS">HTTPS</option><option value="SVCB">SVCB</option>
      <option value="TLSA">TLSA</option><option value="PTR">PTR</option>
      <option value="SOA">SOA</option><option value="SSHFP">SSHFP</option>
      <option value="CDS">CDS</option><option value="CDNSKEY">CDNSKEY</option>
      <option value="DNSKEY">DNSKEY</option><option value="DS">DS</option>
    </select>
  </div>
  <div id="rec-form" style="padding:.85rem 1rem;font-size:.85rem"></div>
  <div style="padding:.5rem 1rem;border-top:1px solid var(--border-light);display:flex;gap:.4rem;align-items:center;flex-wrap:wrap">
    <label style="font-size:.78rem"><input type="checkbox" id="rec-bump" checked> Bump serial</label>
    <label style="font-size:.78rem"><input type="checkbox" id="rec-reload" checked> rndc reload</label>
    <button class="ec2-btn ec2-btn-sm ec2-btn-primary" style="margin-left:auto" onclick="addRecord()">Append Record</button>
  </div>
  <pre id="rec-out" style="margin:0;padding:.5rem 1rem;font-size:.74rem;max-height:160px;overflow:auto;background:var(--bg-accent);border-top:1px solid var(--border-light)"></pre>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header" style="display:flex;gap:.6rem;align-items:center">
    <span>Zone:</span>
    <input type="text" id="zone-name" class="ec2-input" value="<?= $h($zone) ?>" placeholder="example.com" style="width:240px;font-family:var(--mono);font-size:.85rem">
    <button class="ec2-btn ec2-btn-sm" onclick="loadZoneFile()">Load</button>
    <span id="zone-path" style="margin-left:auto;font-family:var(--mono);font-size:.78rem;color:var(--text-secondary)"></span>
    <a class="ec2-btn ec2-btn-sm" href="/bind-zones.php">All Zones</a>
  </div>
</div>

<div style="display:grid;grid-template-columns:2fr 1fr;gap:1rem">
  <div class="card">
    <div class="card-header"><span>Zone File</span>
      <div style="display:flex;gap:.4rem">
        <button class="ec2-btn ec2-btn-sm" onclick="validateZone()">Validate</button>
        <button class="ec2-btn ec2-btn-sm" onclick="saveZone(false,false)">Save Only</button>
        <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="saveZone(true,true)">Save + Bump + Reload</button>
      </div>
    </div>
    <textarea id="zone-content" class="ec2-input" style="width:100%;height:560px;font-family:var(--mono);font-size:.78rem;border-radius:0;border-left:0;border-right:0" placeholder="Load a zone to edit"></textarea>
    <div id="zone-diff" style="padding:.5rem .75rem;font-size:.78rem;color:var(--text-secondary);border-top:1px solid var(--border-light);background:var(--bg-accent)"></div>
  </div>

  <div>
    <div class="card" style="margin-bottom:1rem">
      <div class="card-header">Validation Output</div>
      <pre id="validate-out" style="margin:0;padding:.75rem;font-size:.76rem;max-height:240px;overflow:auto;background:var(--bg-accent)">(no validation run yet)</pre>
    </div>

    <div class="card" style="margin-bottom:1rem">
      <div class="card-header"><span>Backups</span>
        <button class="ec2-btn ec2-btn-sm" onclick="loadBackups()">Refresh</button>
      </div>
      <div id="backups-list" style="padding:.5rem;font-size:.8rem">Click Refresh to list <code>*.bak.*</code> files.</div>
    </div>

    <div class="card">
      <div class="card-header">Save Result</div>
      <pre id="save-out" style="margin:0;padding:.75rem;font-size:.76rem;max-height:200px;overflow:auto;background:var(--bg-accent)"></pre>
    </div>
  </div>
</div>

</main>

<script>
let _origContent = '';

function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

async function dnsPost(action, body){
    const fd = new FormData();
    fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try {
        const r = await fetch(window.location.pathname, { method:'POST', body:fd, credentials:'same-origin' });
        return await r.json();
    } catch (e) { return { ok:false, error:e.message }; }
}

function getZone(){ return (document.getElementById('zone-name').value || '').trim().toLowerCase(); }
function setOut(id, text, ok){
    const el = document.getElementById(id);
    el.textContent = text || '';
    el.style.color = ok === false ? 'var(--red)' : '';
}

function updateDiff(){
    const cur = document.getElementById('zone-content').value;
    const dirty = cur !== _origContent;
    document.getElementById('zone-diff').textContent = dirty
        ? '● Unsaved changes (' + (cur.length - _origContent.length) + ' char delta)'
        : '✓ No pending changes';
    document.getElementById('zone-diff').style.color = dirty ? 'var(--amber, #b45309)' : 'var(--green, #047857)';
}

async function loadZoneFile(){
    const zone = getZone();
    if (!zone){ alert('Enter a zone name'); return; }
    setOut('save-out','');
    document.getElementById('zone-content').value = 'Loading...';
    const r = await dnsPost('load', { zone });
    if (!r.ok){ setOut('save-out', r.error||'load failed', false); return; }
    document.getElementById('zone-path').textContent = r.path || '';
    const data = r.data || {};
    const text = data.content != null ? data.content : (data.error ? '/* ' + data.error + ' */' : '');
    document.getElementById('zone-content').value = text;
    _origContent = text;
    updateDiff();
}

async function validateZone(){
    const zone = getZone();
    if (!zone){ alert('Enter a zone name'); return; }
    setOut('validate-out','running named-checkzone...');
    const r = await dnsPost('validate', { zone });
    const d = r.data || {};
    const out = d.output || d.stdout || JSON.stringify(d, null, 2);
    setOut('validate-out', out, !!d.error);
}

async function saveZone(bump, reload){
    const zone = getZone();
    if (!zone){ alert('Enter a zone name'); return; }
    const content = document.getElementById('zone-content').value;
    if (!content.trim()){ alert('Empty content — refusing to save'); return; }
    if (!confirm((bump?'Bump serial + ':'') + 'Save' + (reload?' + rndc reload':'') + ' for ' + zone + '?')) return;
    setOut('save-out','saving...');
    const r = await dnsPost('save', { zone, content, bump_serial: bump?'1':'', reload: reload?'1':'' });
    const d = r.data || {};
    setOut('save-out', JSON.stringify(d, null, 2), !!d.error);
    if (d.ok || d.saved) {
        _origContent = content;
        updateDiff();
        loadBackups();
    }
}

async function loadBackups(){
    const zone = getZone();
    if (!zone) return;
    document.getElementById('backups-list').innerHTML = 'Loading...';
    const r = await dnsPost('backups', { zone });
    const list = (r.data && (r.data.backups || r.data)) || [];
    if (!Array.isArray(list) || list.length === 0){
        document.getElementById('backups-list').innerHTML = '<em>No backups found</em>';
        return;
    }
    let html = '<table style="width:100%;font-size:.78rem"><thead><tr><th style="text-align:left">File</th><th>Size</th><th></th></tr></thead><tbody>';
    list.forEach(b => {
        const path = b.path || b.name || b;
        const size = b.size || '';
        html += '<tr><td style="font-family:var(--mono);font-size:.72rem">' + esc(path) + '</td><td style="text-align:right">' + esc(size) + '</td>'
              + '<td style="text-align:right"><button class="ec2-btn ec2-btn-sm" onclick="restoreBackup(\'' + esc(path).replace(/\'/g,'\\\'') + '\')">Restore</button></td></tr>';
    });
    html += '</tbody></table>';
    document.getElementById('backups-list').innerHTML = html;
}

async function restoreBackup(path){
    if (!confirm('Restore zone from backup ' + path + '? Current contents will be backed up first.')) return;
    const r = await dnsPost('restore', { zone: getZone(), backup: path });
    setOut('save-out', JSON.stringify(r.data || r, null, 2), !r.ok);
    loadZoneFile();
}

document.getElementById('zone-content').addEventListener('input', updateDiff);
window.addEventListener('load', () => { if (getZone()) loadZoneFile(); });

// ─────────────────────────────────────────────────────────────────
// Structured record-add panel (18 RR types).
// ─────────────────────────────────────────────────────────────────
const RR_TEMPLATES = {
    A:       () => baseRow('Name','rname','@') + baseRow('IPv4','target',''),
    AAAA:    () => baseRow('Name','rname','@') + baseRow('IPv6','target',''),
    CNAME:   () => baseRow('Name','rname','www') + baseRow('Target FQDN','target',''),
    MX:      () => baseRow('Name','rname','@') + numRow('Priority','priority',10) + baseRow('Mail Server','target',''),
    TXT:     () => baseRow('Name','rname','@') + textareaRow('Value','target','') + helperBlock(),
    SRV:     () => baseRow('Name','rname','_sip._tcp') + numRow('Priority','priority',10) + numRow('Weight','weight',10) + numRow('Port','port',5060) + baseRow('Target FQDN','target',''),
    CAA:     () => baseRow('Name','rname','@') + numRow('Flags','flags',0) + selectRow('Tag','tag',['issue','issuewild','iodef','contactemail','contactphone']) + baseRow('Value','target','letsencrypt.org'),
    NS:      () => baseRow('Name','rname','@') + baseRow('Nameserver FQDN','target',''),
    HTTPS:   () => svcbForm('HTTPS'),
    SVCB:    () => svcbForm('SVCB'),
    TLSA:    () => tlsaForm(),
    PTR:     () => baseRow('Name (in-arpa)','rname','') + baseRow('Target FQDN','target',''),
    SOA:     () => soaForm(),
    SSHFP:   () => baseRow('Name','rname','@')
                   + selectRow('Algorithm','sshfp_algo',[['1','RSA'],['2','DSA'],['3','ECDSA'],['4','Ed25519']])
                   + selectRow('FP Type','sshfp_fp_type',[['1','SHA1'],['2','SHA256']])
                   + baseRow('Fingerprint (hex)','target',''),
    CDS:     () => dsForm('CDS'),
    DS:      () => dsForm('DS'),
    CDNSKEY: () => dnskeyForm('CDNSKEY', false),
    DNSKEY:  () => dnskeyForm('DNSKEY', true),
};

function fldId(n){ return 'fld-' + n; }
function baseRow(label, name, dflt){
    return '<div style="display:grid;grid-template-columns:140px 1fr;gap:.4rem;margin-bottom:.4rem;align-items:center">'
        + '<label>' + esc(label) + '</label>'
        + '<input type="text" id="' + fldId(name) + '" class="ec2-input" value="' + esc(dflt) + '">'
        + '</div>';
}
function textareaRow(label, name, dflt){
    return '<div style="display:grid;grid-template-columns:140px 1fr;gap:.4rem;margin-bottom:.4rem;align-items:start">'
        + '<label>' + esc(label) + '</label>'
        + '<textarea id="' + fldId(name) + '" class="ec2-input" rows="2">' + esc(dflt) + '</textarea>'
        + '</div>';
}
function numRow(label, name, dflt){
    return '<div style="display:grid;grid-template-columns:140px 1fr;gap:.4rem;margin-bottom:.4rem;align-items:center">'
        + '<label>' + esc(label) + '</label>'
        + '<input type="number" id="' + fldId(name) + '" class="ec2-input" value="' + esc(dflt) + '">'
        + '</div>';
}
function selectRow(label, name, opts){
    const opt = opts.map(o => Array.isArray(o)
        ? '<option value="' + esc(o[0]) + '">' + esc(o[1]) + '</option>'
        : '<option value="' + esc(o) + '">' + esc(o) + '</option>'
    ).join('');
    return '<div style="display:grid;grid-template-columns:140px 1fr;gap:.4rem;margin-bottom:.4rem;align-items:center">'
        + '<label>' + esc(label) + '</label>'
        + '<select id="' + fldId(name) + '" class="ec2-input">' + opt + '</select>'
        + '</div>';
}
function helperBlock(){
    return '<div style="margin-top:.4rem;font-size:.76rem;color:var(--text-secondary)">'
        + 'Helpers: '
        + '<a href="#" onclick="setTxt(\'v=spf1 mx -all\');return false">SPF</a> · '
        + '<a href="#" onclick="setTxt(\'v=DMARC1; p=reject; rua=mailto:davestj@gmail.com\');return false">DMARC</a> · '
        + '<a href="#" onclick="setTxt(\'v=DKIM1; k=rsa; p=...\');return false">DKIM</a>'
        + '</div>';
}
function setTxt(s){ document.getElementById('fld-target').value = s; }

function svcbForm(t){
    return baseRow('Name','rname','@')
         + numRow('Priority','priority',1)
         + baseRow('Target FQDN (or .)','target','.')
         + '<div style="margin-top:.5rem;font-size:.78rem;font-weight:600">SvcParams (RFC 9460)</div>'
         + baseRow('alpn (csv)','svc_alpn','h2,h3')
         + numRow('port','svc_port',443)
         + baseRow('ipv4hint (csv)','svc_ipv4','')
         + baseRow('ipv6hint (csv)','svc_ipv6','');
}

function tlsaForm(){
    return baseRow('Owner (auto if blank)','rname','')
         + numRow('Port','tlsa_port',443)
         + selectRow('Protocol','tlsa_proto',['tcp','udp','sctp'])
         + baseRow('Host','tlsa_host','')
         + selectRow('Cert Usage','tlsa_usage',[['0','PKIX-TA'],['1','PKIX-EE'],['2','DANE-TA'],['3','DANE-EE']])
         + selectRow('Selector','tlsa_selector',[['0','Full Cert'],['1','SubjectPublicKeyInfo']])
         + selectRow('Matching Type','tlsa_mtype',[['0','Full'],['1','SHA-256'],['2','SHA-512']])
         + textareaRow('Cert data (hex)','target','')
         + '<div style="text-align:right;margin-top:.4rem"><button class="ec2-btn ec2-btn-sm" onclick="autoPinTLSA()">Auto-pin from current cert</button></div>';
}

function soaForm(){
    return baseRow('mname (primary NS)','soa_mname','ns0.mcaster1.net')
         + baseRow('rname (admin email)','soa_rname','davestj.gmail.com')
         + numRow('Serial','soa_serial', new Date().toISOString().slice(0,10).replace(/-/g,'') + '01')
         + numRow('Refresh','soa_refresh',7200)
         + numRow('Retry','soa_retry',3600)
         + numRow('Expire','soa_expire',1209600)
         + numRow('Minimum (negative TTL)','soa_minimum',600);
}

function dsForm(t){
    return baseRow('Name','rname','@')
         + numRow('Key Tag','ds_keytag',0)
         + numRow('Algorithm','ds_algo',8)
         + selectRow('Digest Type','ds_digest_type',[['1','SHA-1'],['2','SHA-256'],['4','SHA-384']])
         + textareaRow('Digest (hex)','target','');
}

function dnskeyForm(t, readonly){
    const hint = readonly ? ' style="opacity:.7"' : '';
    return '<div' + hint + '>'
         + baseRow('Name','rname','@')
         + numRow('Flags','dnskey_flags',257)
         + numRow('Protocol','dnskey_protocol',3)
         + numRow('Algorithm','dnskey_algo',8)
         + textareaRow('Public Key (base64)','target','')
         + '</div>'
         + (readonly ? '<p style="font-size:.76rem;color:var(--text-secondary);margin:.3rem 0 0">DNSKEY records are normally generated by dnssec-signzone — direct edits are intentionally read-only here.</p>' : '');
}

function renderRecForm(){
    const t = document.getElementById('rec-type').value;
    const fn = RR_TEMPLATES[t] || (() => '');
    document.getElementById('rec-form').innerHTML =
        numRow('TTL (0=zone default)','rttl',0) + fn();
}

async function addRecord(){
    const zone = getZone();
    if (!zone){ alert('Enter a zone'); return; }
    const t = document.getElementById('rec-type').value;
    if (t === 'DNSKEY'){ alert('DNSKEY direct-add disabled — use dnssec-signzone'); return; }

    const body = { zone, rtype: t,
        bump_serial: document.getElementById('rec-bump').checked ? '1' : '',
        reload:      document.getElementById('rec-reload').checked ? '1' : '' };
    document.querySelectorAll('#rec-form [id^="fld-"]').forEach(el => {
        body[el.id.replace(/^fld-/, '')] = el.value;
    });
    const r = await dnsPost('add_record', body);
    document.getElementById('rec-out').textContent =
        (r.line ? 'Appended:\n  ' + r.line + '\n\n' : '')
        + JSON.stringify(r.data || r, null, 2);
    if (r.ok){
        loadZoneFile();
        loadBackups();
    }
}

async function autoPinTLSA(){
    const host = (document.getElementById('fld-tlsa_host').value || '').trim();
    const port = parseInt(document.getElementById('fld-tlsa_port').value || '443', 10);
    if (!host){ alert('Enter host first'); return; }
    const r = await dnsPost('tlsa_pin', { host, port });
    if (!r.ok){ alert(r.error || 'pin failed'); return; }
    const sel = parseInt(document.getElementById('fld-tlsa_selector').value || '1', 10);
    const fp  = sel === 1 ? (r.spki_sha256 || '') : (r.cert_sha256 || '');
    document.getElementById('fld-target').value = (fp || '').toUpperCase();
    document.getElementById('fld-tlsa_mtype').value = '1';
    document.getElementById('rec-out').textContent = 'Pinned ' + (sel === 1 ? 'SPKI' : 'cert') + ' SHA-256: ' + fp;
}

renderRecForm();
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

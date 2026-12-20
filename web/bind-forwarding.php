<?php
/**
 * BIND9 — GoDaddy-style HTTP Forwarding.
 *
 * NOT BIND query forwarding. Each rule is an HTTP redirect (301 / 302 /
 * masked iframe) for <subdomain>.<zone> served by the us-west redirect
 * server (15.204.91.208). The full pipeline:
 *   1. Insert/update row in dns_http_forwarding.
 *   2. Inject <host> A 15.204.91.208 into /etc/bind/zones/db.<zone>,
 *      bump SOA serial, rndc reload <zone>. NEVER restart.
 *   3. Issue Let's Encrypt cert via certbot-webroot at /var/www/letsencrypt
 *      (only if not already present).
 *   4. Render nginx vhost from etc/nginx-templates/forward.conf.tmpl,
 *      drop at /etc/nginx/sites-enabled/forward-<zone>.conf.
 *   5. nginx -t && nginx -s reload. Reload, never restart.
 *
 * Hard rules:
 *   - Path validation is enforced for every file path passed to the agent.
 *   - No DKIM regen — this feature does not touch DKIM at all.
 *   - JSON-only AJAX surface, runs BEFORE header.php.
 *   - Prepared statements for ALL SQL.
 *   - h() for ALL HTML output.
 *   - No exit()/die() inside business logic — bind_handle_ajax owns exit.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND HTTP Forwarding';

require_once __DIR__ . '/app/inc/bind-shared.php';

// ─────────────────────────────────────────────────────────────────────
// Path / field validation helpers — every path that lands at the agent
// must satisfy these. Anything outside the allow-list is rejected before
// the agent is contacted.
// ─────────────────────────────────────────────────────────────────────

function fwd_validate_zone_strict(string $z): ?string {
    return bind_validate_zone($z);
}

function fwd_validate_subdomain(string $s): ?string {
    $s = strtolower(trim($s));
    if ($s === '' || $s === '@') return '@';
    if (strlen($s) > 63) return null;
    if (!preg_match('/^[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?$/', $s)) return null;
    if (str_contains($s, '..')) return null;
    return $s;
}

function fwd_validate_dest_url(string $url): ?string {
    $url = trim($url);
    if ($url === '' || strlen($url) > 2048) return null;
    if (!preg_match('#^https?://[a-z0-9][a-z0-9\.\-]+(:\d+)?(/[^\s\'"<>]*)?$#i', $url)) return null;
    if (str_contains($url, '..')) return null;
    return $url;
}

function fwd_validate_forward_type(string $t): ?string {
    return in_array($t, ['permanent', 'temporary', 'masked'], true) ? $t : null;
}

function fwd_validate_zone_path(string $zone): ?string {
    $p = '/etc/bind/zones/db.' . $zone;
    return bind_validate_path($p);
}

function fwd_validate_nginx_path(string $zone): ?string {
    $p = '/etc/nginx/sites-enabled/forward-' . $zone . '.conf';
    if (str_contains($p, "\0") || str_contains($p, '..')) return null;
    if (!preg_match('#^/etc/nginx/sites-enabled/forward-[a-z0-9][a-z0-9\.\-]+\.conf$#', $p)) return null;
    return $p;
}

// ─────────────────────────────────────────────────────────────────────
// DB layer — prepared statements only.
// ─────────────────────────────────────────────────────────────────────

function fwd_table_exists(): bool {
    try {
        $row = db_row("SHOW TABLES LIKE 'dns_http_forwarding'");
        return $row !== null;
    } catch (\Throwable $e) {
        return false;
    }
}

function fwd_audit(?int $rule_id, ?string $fqdn, ?int $actor, string $action, string $detail = '', bool $success = true): void {
    try {
        db_run(
            "INSERT INTO dns_http_forwarding_audit (rule_id, fqdn, actor_user_id, action, detail, success)
             VALUES (?, ?, ?, ?, ?, ?)",
            [$rule_id, $fqdn, $actor, $action, $detail, $success ? 1 : 0]
        );
    } catch (\Throwable $e) {
        // Audit failure must not break the flow.
    }
}

function fwd_list_rules(?string $zone): array {
    if ($zone) {
        return db_rows(
            "SELECT * FROM dns_http_forwarding WHERE zone = ? ORDER BY fqdn",
            [$zone]
        ) ?: [];
    }
    return db_rows("SELECT * FROM dns_http_forwarding ORDER BY zone, fqdn") ?: [];
}

// ─────────────────────────────────────────────────────────────────────
// Side-effect helpers — talk to the us-west cloud agent.
// Each helper returns ['ok'=>bool, 'output'=>string].
// ─────────────────────────────────────────────────────────────────────

function fwd_inject_a_record(string $zone, string $sub, string $target): array {
    // Use the existing DnsApi add-record flow via the local /api/dns/v1/.
    // This avoids re-implementing zone-file parsing on the agent side.
    $name = $sub === '@' ? '@' : $sub;
    $resp = bind_agent('/dns/zone/record', 'POST', [
        'domain' => $zone,
        'name'   => $name,
        'type'   => 'A',
        'data'   => $target,
        'ttl'    => 300,
    ]);
    if (!is_array($resp)) return ['ok' => false, 'output' => 'agent unreachable'];
    if (isset($resp['error'])) return ['ok' => false, 'output' => (string)$resp['error']];
    return ['ok' => true, 'output' => $resp['output'] ?? 'A record inserted'];
}

function fwd_remove_a_record(string $zone, string $sub, string $target): array {
    $name = $sub === '@' ? '@' : $sub;
    $resp = bind_agent('/dns/zone/record', 'DELETE', [
        'domain' => $zone,
        'name'   => $name,
        'type'   => 'A',
        'data'   => $target,
    ]);
    if (!is_array($resp)) return ['ok' => false, 'output' => 'agent unreachable'];
    if (isset($resp['error'])) return ['ok' => false, 'output' => (string)$resp['error']];
    return ['ok' => true, 'output' => $resp['output'] ?? 'A record removed'];
}

function fwd_issue_le_cert(string $fqdn): array {
    // Path-validated: only /etc/letsencrypt/live/<fqdn>/ is allowed.
    if (!preg_match('/^[a-z0-9][a-z0-9\.\-]+\.[a-z]{2,}$/', $fqdn)) {
        return ['ok' => false, 'output' => 'invalid fqdn for cert'];
    }
    $resp = bind_agent('/letsencrypt/issue', 'POST', [
        'domain'  => $fqdn,
        'webroot' => '/var/www/letsencrypt',
        'agree_tos' => true,
    ]);
    if (!is_array($resp)) return ['ok' => false, 'output' => 'agent unreachable'];
    if (isset($resp['error'])) return ['ok' => false, 'output' => (string)$resp['error']];
    // NEVER log key bytes — agent must never echo them.
    return ['ok' => true, 'output' => $resp['output'] ?? 'cert issued'];
}

function fwd_render_nginx_vhost(array $rule): array {
    $zone = (string)$rule['zone'];
    $fqdn = (string)$rule['fqdn'];
    $dest = (string)$rule['destination_url'];
    $type = (string)$rule['forward_type'];

    $vhost_path = fwd_validate_nginx_path($zone);
    if (!$vhost_path) return ['ok' => false, 'output' => 'invalid nginx path'];

    // Map forward type to nginx behaviour.
    $body = '';
    $cert = '/etc/letsencrypt/live/' . $fqdn . '/fullchain.pem';
    $key  = '/etc/letsencrypt/live/' . $fqdn . '/privkey.pem';

    if ($type === 'permanent' || $type === 'temporary') {
        $code = $type === 'permanent' ? 301 : 302;
        $body  = "server {\n";
        $body .= "    listen      80;\n    listen      [::]:80;\n";
        $body .= "    server_name {$fqdn};\n";
        $body .= "    return      {$code} {$dest}\$request_uri;\n}\n\n";
        $body .= "server {\n";
        $body .= "    listen              443 ssl http2;\n    listen              [::]:443 ssl http2;\n";
        $body .= "    server_name         {$fqdn};\n";
        $body .= "    ssl_certificate     {$cert};\n    ssl_certificate_key {$key};\n";
        $body .= "    ssl_protocols       TLSv1.2 TLSv1.3;\n    ssl_ciphers         HIGH:!aNULL:!MD5;\n";
        $body .= "    location / { return {$code} {$dest}\$request_uri; }\n}\n";
    } else { // masked
        $masked_root = '/var/www/forward-' . $zone . '/' . $fqdn;
        $body  = "server {\n    listen 80;\n    server_name {$fqdn};\n    return 301 https://\$host\$request_uri;\n}\n\n";
        $body .= "server {\n";
        $body .= "    listen              443 ssl http2;\n    server_name         {$fqdn};\n";
        $body .= "    ssl_certificate     {$cert};\n    ssl_certificate_key {$key};\n";
        $body .= "    ssl_protocols       TLSv1.2 TLSv1.3;\n";
        $body .= "    root  {$masked_root};\n    index index.html;\n";
        $body .= "    location /.well-known/acme-challenge/ { alias /var/www/letsencrypt/.well-known/acme-challenge/; }\n}\n";
    }

    // Ship the rendered config + masking iframe HTML (when applicable) to
    // the agent. Path-validated server-side too.
    $payload = [
        'path'    => $vhost_path,
        'content' => $body,
    ];
    if ($type === 'masked') {
        $payload['masked_html'] = "<!doctype html><meta charset=\"utf-8\">"
            . "<title>" . $fqdn . "</title>"
            . "<iframe src=\"" . $dest . "\" style=\"position:fixed;inset:0;border:0;width:100%;height:100%\"></iframe>";
        $payload['masked_path'] = '/var/www/forward-' . $zone . '/' . $fqdn . '/index.html';
    }

    $resp = bind_agent('/nginx/forward/install', 'POST', $payload);
    if (!is_array($resp)) return ['ok' => false, 'output' => 'agent unreachable'];
    if (isset($resp['error'])) return ['ok' => false, 'output' => (string)$resp['error']];
    return ['ok' => true, 'output' => $resp['output'] ?? 'nginx vhost installed', 'path' => $vhost_path];
}

function fwd_remove_nginx_vhost(string $zone, string $fqdn): array {
    $vhost_path = fwd_validate_nginx_path($zone);
    if (!$vhost_path) return ['ok' => false, 'output' => 'invalid nginx path'];
    $resp = bind_agent('/nginx/forward/remove', 'POST', [
        'path' => $vhost_path,
        'fqdn' => $fqdn,
    ]);
    if (!is_array($resp)) return ['ok' => false, 'output' => 'agent unreachable'];
    if (isset($resp['error'])) return ['ok' => false, 'output' => (string)$resp['error']];
    return ['ok' => true, 'output' => $resp['output'] ?? 'nginx vhost removed'];
}

// ─────────────────────────────────────────────────────────────────────
// AJAX dispatch — runs BEFORE header.php (per feedback_ajax_json_only).
// ─────────────────────────────────────────────────────────────────────

bind_handle_ajax([

    'list' => function (array $p, array $u): array {
        if (!fwd_table_exists()) {
            return ['ok' => true, 'rules' => [], 'schema_pending' => true,
                    'note' => 'Run sql/migrations/009_dns_http_forwarding.sql then refresh.'];
        }
        $zone = isset($p['zone']) ? (string)$p['zone'] : '';
        $zone = $zone === '' ? null : fwd_validate_zone_strict($zone);
        if ($zone === null && isset($p['zone']) && $p['zone'] !== '') {
            return ['ok' => false, 'error' => 'invalid zone'];
        }
        $rules = fwd_list_rules($zone);
        return ['ok' => true, 'rules' => $rules];
    },

    'create' => function (array $p, array $u): array {
        if (!fwd_table_exists()) return ['ok' => false, 'error' => 'schema not migrated — apply 009_dns_http_forwarding.sql'];

        $zone = fwd_validate_zone_strict((string)($p['zone'] ?? ''));
        $sub  = fwd_validate_subdomain((string)($p['subdomain'] ?? '@'));
        $dest = fwd_validate_dest_url((string)($p['destination_url'] ?? ''));
        $type = fwd_validate_forward_type((string)($p['forward_type'] ?? 'permanent'));
        $scheme = in_array(($p['scheme'] ?? 'https'), ['http','https'], true) ? $p['scheme'] : 'https';

        if (!$zone)  return ['ok' => false, 'error' => 'invalid zone'];
        if (!$sub)   return ['ok' => false, 'error' => 'invalid subdomain'];
        if (!$dest)  return ['ok' => false, 'error' => 'invalid destination URL'];
        if (!$type)  return ['ok' => false, 'error' => 'invalid forward type'];

        $fqdn = ($sub === '@') ? $zone : ($sub . '.' . $zone);
        // Path validation guards before any agent call.
        if (!fwd_validate_zone_path($zone))   return ['ok' => false, 'error' => 'zone path validation failed'];
        if (!fwd_validate_nginx_path($zone))  return ['ok' => false, 'error' => 'nginx path validation failed'];

        $actor = isset($u['id']) ? (int)$u['id'] : 0;
        $target = '15.204.91.208';

        // 1. DB row first — pending state. Side-effects update on success.
        try {
            db_run(
                "INSERT INTO dns_http_forwarding
                    (zone, subdomain, fqdn, scheme, destination_url, forward_type,
                     a_record_target, status, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?)
                 ON DUPLICATE KEY UPDATE
                    scheme=VALUES(scheme),
                    destination_url=VALUES(destination_url),
                    forward_type=VALUES(forward_type),
                    status='pending',
                    last_error=NULL,
                    updated_at=CURRENT_TIMESTAMP",
                [$zone, $sub, $fqdn, $scheme, $dest, $type, $target, $actor ?: null]
            );
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'db insert failed: ' . $e->getMessage()];
        }
        $rule_id = (int)db_scalar("SELECT id FROM dns_http_forwarding WHERE fqdn = ?", [$fqdn]);
        fwd_audit($rule_id, $fqdn, $actor ?: null, 'create.start', 'type=' . $type);

        // 2. A record.
        $a = fwd_inject_a_record($zone, $sub, $target);
        if (!$a['ok']) {
            db_run("UPDATE dns_http_forwarding SET status='error', last_error=? WHERE id=?",
                [substr('A-record: ' . $a['output'], 0, 4000), $rule_id]);
            fwd_audit($rule_id, $fqdn, $actor ?: null, 'create.a_record', $a['output'], false);
            return ['ok' => false, 'error' => 'A record injection failed: ' . $a['output'], 'rule_id' => $rule_id];
        }
        db_run("UPDATE dns_http_forwarding SET a_record_added=1 WHERE id=?", [$rule_id]);
        fwd_audit($rule_id, $fqdn, $actor ?: null, 'create.a_record', 'ok');

        // 3. LE cert.
        $cert = fwd_issue_le_cert($fqdn);
        if (!$cert['ok']) {
            db_run("UPDATE dns_http_forwarding SET status='error', last_error=? WHERE id=?",
                [substr('LE: ' . $cert['output'], 0, 4000), $rule_id]);
            fwd_audit($rule_id, $fqdn, $actor ?: null, 'create.le_cert', $cert['output'], false);
            return ['ok' => false, 'error' => 'cert issuance failed: ' . $cert['output'], 'rule_id' => $rule_id];
        }
        db_run("UPDATE dns_http_forwarding SET le_cert_name=?, le_cert_issued=1 WHERE id=?",
            [$fqdn, $rule_id]);
        fwd_audit($rule_id, $fqdn, $actor ?: null, 'create.le_cert', 'ok');

        // 4. nginx vhost.
        $rule = db_row("SELECT * FROM dns_http_forwarding WHERE id=?", [$rule_id]);
        $ng = fwd_render_nginx_vhost($rule);
        if (!$ng['ok']) {
            db_run("UPDATE dns_http_forwarding SET status='error', last_error=? WHERE id=?",
                [substr('nginx: ' . $ng['output'], 0, 4000), $rule_id]);
            fwd_audit($rule_id, $fqdn, $actor ?: null, 'create.nginx', $ng['output'], false);
            return ['ok' => false, 'error' => 'nginx vhost install failed: ' . $ng['output'], 'rule_id' => $rule_id];
        }
        db_run("UPDATE dns_http_forwarding SET nginx_vhost_path=?, status='active', last_error=NULL WHERE id=?",
            [$ng['path'] ?? null, $rule_id]);
        fwd_audit($rule_id, $fqdn, $actor ?: null, 'create.nginx', 'ok');

        return ['ok' => true, 'rule_id' => $rule_id, 'fqdn' => $fqdn,
                'msg' => "Forwarding rule active for {$fqdn}"];
    },

    'delete' => function (array $p, array $u): array {
        if (!fwd_table_exists()) return ['ok' => false, 'error' => 'schema not migrated'];
        $rule_id = (int)($p['rule_id'] ?? 0);
        if ($rule_id <= 0) return ['ok' => false, 'error' => 'rule_id required'];
        $rule = db_row("SELECT * FROM dns_http_forwarding WHERE id=?", [$rule_id]);
        if (!$rule) return ['ok' => false, 'error' => 'rule not found'];
        $revoke = !empty($p['revoke_cert']);
        $remove_a = !empty($p['remove_a_record']);
        $actor = isset($u['id']) ? (int)$u['id'] : 0;

        // 1. Remove nginx vhost.
        $ng = fwd_remove_nginx_vhost((string)$rule['zone'], (string)$rule['fqdn']);
        fwd_audit($rule_id, $rule['fqdn'], $actor ?: null, 'delete.nginx', $ng['output'], $ng['ok']);

        // 2. Optionally remove A record.
        if ($remove_a) {
            $a = fwd_remove_a_record((string)$rule['zone'], (string)$rule['subdomain'], (string)$rule['a_record_target']);
            fwd_audit($rule_id, $rule['fqdn'], $actor ?: null, 'delete.a_record', $a['output'], $a['ok']);
        }

        // 3. Optionally revoke LE cert.
        if ($revoke && !empty($rule['le_cert_name'])) {
            $resp = bind_agent('/letsencrypt/revoke', 'POST', ['domain' => $rule['le_cert_name']]);
            $ok = is_array($resp) && !isset($resp['error']);
            fwd_audit($rule_id, $rule['fqdn'], $actor ?: null, 'delete.le_revoke',
                $ok ? 'ok' : (string)($resp['error'] ?? 'agent unreachable'), $ok);
        }

        // 4. Drop the row.
        db_run("DELETE FROM dns_http_forwarding WHERE id=?", [$rule_id]);
        fwd_audit($rule_id, $rule['fqdn'], $actor ?: null, 'delete.row', 'ok');

        return ['ok' => true, 'msg' => 'Forwarding rule removed: ' . $rule['fqdn']];
    },
]);

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();

// Read ?zone=<name> query param (validated server-side too in JS).
$zone_param = isset($_GET['zone']) ? bind_validate_zone((string)$_GET['zone']) : null;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1100px;margin:0 auto">

<?php bind_page_header(
    'HTTP Forwarding',
    'GoDaddy-style HTTP redirects (301 / 302 / masked) tied to BIND zones served by ns0/ns1.mcaster1.net.',
    $icons['secondary']
); ?>

<div class="card" style="margin-bottom:1rem;border-left:4px solid var(--mcaster-blue, #0ea5e9)">
  <div style="padding:.85rem 1rem;font-size:.85rem;line-height:1.55">
    <strong>Heads-up:</strong> This zone needs to be on <code>ns0.mcaster1.net</code> / <code>ns1.mcaster1.net</code> for forwarding to resolve. If it isn't, the migration is queued in the <a href="/bind-migrations.php">Domain Migrations panel</a> (queued).
  </div>
</div>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header"><span>New forwarding rule</span></div>
  <form id="fwd-form" onsubmit="submitForwarding(event)" style="padding:1rem">
    <div style="margin-bottom:.65rem">
      <label style="font-size:.78rem;color:var(--text-secondary)">Zone</label>
      <input type="text" id="fwd-zone" class="ec2-input" required value="<?= h($zone_param ?? '') ?>" <?= $zone_param ? 'readonly' : '' ?> placeholder="example.com" style="font-family:var(--mono)">
    </div>

    <div style="display:grid;grid-template-columns:1fr 140px;gap:.5rem;margin-bottom:.65rem">
      <div>
        <label style="font-size:.78rem;color:var(--text-secondary)">Source — subdomain</label>
        <input type="text" id="fwd-sub" class="ec2-input" value="@" placeholder="@ for apex, or label">
      </div>
      <div>
        <label style="font-size:.78rem;color:var(--text-secondary)">&nbsp;</label>
        <div style="font-size:.82rem;padding-top:.45rem;color:var(--text-secondary)">.<span id="fwd-zone-echo"><?= h($zone_param ?? 'example.com') ?></span></div>
      </div>
    </div>

    <div style="display:grid;grid-template-columns:140px 1fr;gap:.5rem;margin-bottom:.65rem">
      <div>
        <label style="font-size:.78rem;color:var(--text-secondary)">Scheme</label>
        <select id="fwd-scheme" class="ec2-input">
          <option value="https">https://</option>
          <option value="http">http://</option>
        </select>
      </div>
      <div>
        <label style="font-size:.78rem;color:var(--text-secondary)">Destination URL</label>
        <input type="url" id="fwd-dest" class="ec2-input" required placeholder="https://example.com">
      </div>
    </div>

    <fieldset style="border:1px solid var(--border-light);border-radius:.4rem;padding:.5rem .75rem;margin-bottom:.65rem">
      <legend style="font-size:.78rem;color:var(--text-secondary);padding:0 .35rem">Forward type</legend>
      <label style="display:block;margin:.2rem 0"><input type="radio" name="fwd-type" value="permanent" checked> <strong>Permanent (301)</strong> — Search engines update their index</label>
      <label style="display:block;margin:.2rem 0"><input type="radio" name="fwd-type" value="temporary"> <strong>Temporary (302)</strong> — Visitors are redirected but search engines keep the original</label>
      <label style="display:block;margin:.2rem 0"><input type="radio" name="fwd-type" value="masked"> <strong>Forward with masking</strong> — URL stays as <code><span id="fwd-mask-host">your.zone</span></code> via iframe</label>
      <p style="margin:.5rem 0 0;font-size:.76rem">
        <a href="https://developer.mozilla.org/en-US/docs/Web/HTTP/Status/301" target="_blank" rel="noopener">What are 301 and 302 redirect pages?</a>
      </p>
    </fieldset>

    <div style="display:flex;gap:.5rem;justify-content:flex-end">
      <button type="button" class="ec2-btn" onclick="resetForm()">Cancel</button>
      <button type="submit" class="ec2-btn ec2-btn-primary">Save</button>
    </div>
    <div id="fwd-msg" style="margin-top:.5rem;font-size:.82rem"></div>
  </form>
</div>

<div class="card">
  <div class="card-header">
    <span>Existing rules</span>
    <button class="ec2-btn ec2-btn-sm" onclick="loadRules()">Refresh</button>
  </div>
  <div id="rules-table" style="padding:.75rem">
    <p class="ec2-loading">Loading rules…</p>
  </div>
</div>

</main>

<script>
const ZONE_PARAM = <?= json_encode($zone_param) ?>;

function esc(s){ if(s==null) return ''; const d=document.createElement('div'); d.textContent=String(s); return d.innerHTML; }

async function dnsPost(action, body){
    const fd = new FormData(); fd.append('ajax_action', action);
    if (body) for (const [k,v] of Object.entries(body)) if (v != null) fd.append(k, v);
    try { const r = await fetch(window.location.pathname, {method:'POST', body:fd, credentials:'same-origin'}); return await r.json(); }
    catch(e){ return {ok:false, error:e.message}; }
}

function syncEchoes(){
    const z = document.getElementById('fwd-zone').value || 'example.com';
    const s = document.getElementById('fwd-sub').value || '@';
    document.getElementById('fwd-zone-echo').textContent = z;
    document.getElementById('fwd-mask-host').textContent = (s === '@' ? z : (s + '.' + z));
}

document.getElementById('fwd-zone').addEventListener('input', syncEchoes);
document.getElementById('fwd-sub').addEventListener('input', syncEchoes);

function resetForm(){
    document.getElementById('fwd-form').reset();
    if (ZONE_PARAM) document.getElementById('fwd-zone').value = ZONE_PARAM;
    document.getElementById('fwd-sub').value = '@';
    document.getElementById('fwd-msg').textContent = '';
    syncEchoes();
}

async function submitForwarding(e){
    e.preventDefault();
    const msg = document.getElementById('fwd-msg');
    msg.textContent = 'Saving…';
    const btn = e.target.querySelector('button[type="submit"]'); if (btn) btn.disabled = true;
    try {
        const body = {
            zone: document.getElementById('fwd-zone').value.trim().toLowerCase(),
            subdomain: document.getElementById('fwd-sub').value.trim().toLowerCase() || '@',
            scheme: document.getElementById('fwd-scheme').value,
            destination_url: document.getElementById('fwd-dest').value.trim(),
            forward_type: document.querySelector('input[name="fwd-type"]:checked').value,
        };
        const r = await dnsPost('create', body);
        if (r.ok) {
            msg.innerHTML = '<span style="color:var(--dnas-green)">' + esc(r.msg || 'Saved') + '</span>';
            await loadRules();
            resetForm();
        } else {
            msg.innerHTML = '<span style="color:var(--red)">' + esc(r.error || 'Save failed') + '</span>';
        }
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function loadRules(){
    const tbl = document.getElementById('rules-table');
    tbl.innerHTML = '<p class="ec2-loading">Loading…</p>';
    const params = ZONE_PARAM ? {zone: ZONE_PARAM} : null;
    const r = await dnsPost('list', params);
    if (r.schema_pending) {
        tbl.innerHTML = '<p class="ec2-empty">Schema not migrated yet. Apply <code>sql/migrations/009_dns_http_forwarding.sql</code> to enable forwarding rules.</p>';
        return;
    }
    if (!r.ok) { tbl.innerHTML = '<p class="ec2-empty" style="color:var(--red)">' + esc(r.error || 'Load failed') + '</p>'; return; }
    const rules = r.rules || [];
    if (!rules.length) { tbl.innerHTML = '<p class="ec2-empty">No forwarding rules yet.</p>'; return; }
    let html = '<table style="width:100%;font-size:.85rem"><thead><tr><th style="text-align:left">FQDN</th><th>Type</th><th style="text-align:left">Destination</th><th>Status</th><th></th></tr></thead><tbody>';
    rules.forEach(r => {
        const typeLabel = r.forward_type === 'permanent' ? '301' : (r.forward_type === 'temporary' ? '302' : 'masked');
        const badge = r.status === 'active' ? '<span class="badge badge-green">active</span>'
                     : r.status === 'error' ? '<span class="badge badge-red">error</span>'
                     : '<span class="badge badge-gray">' + esc(r.status || 'pending') + '</span>';
        html += '<tr>'
              + '<td style="font-weight:600;font-family:var(--mono);font-size:.78rem">' + esc(r.fqdn) + '</td>'
              + '<td>' + esc(typeLabel) + '</td>'
              + '<td style="font-family:var(--mono);font-size:.78rem;word-break:break-all">' + esc(r.destination_url) + '</td>'
              + '<td>' + badge + (r.last_error ? '<div style="font-size:.7rem;color:var(--red)">' + esc(r.last_error) + '</div>' : '') + '</td>'
              + '<td style="text-align:right"><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteRule(' + (parseInt(r.id,10)||0) + ',\'' + esc(r.fqdn) + '\')">Delete</button></td>'
              + '</tr>';
    });
    html += '</tbody></table>';
    tbl.innerHTML = html;
}

async function deleteRule(id, fqdn){
    if (!id) return;
    if (!confirm('Delete forwarding rule for ' + fqdn + '?\n\nClick OK to remove the nginx vhost. You will be asked separately about the A record and the cert.')) return;
    const remove_a = confirm('Also remove the <host> A 15.204.91.208 record from the zone?');
    const revoke   = confirm('Also revoke the Let\'s Encrypt cert for ' + fqdn + '? (cancel to keep it for re-enable)');
    const r = await dnsPost('delete', {rule_id: id, remove_a_record: remove_a ? 1 : 0, revoke_cert: revoke ? 1 : 0});
    if (r.ok) { await loadRules(); }
    else { alert('Delete failed: ' + (r.error || 'unknown')); }
}

window.addEventListener('load', () => { syncEchoes(); loadRules(); });
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

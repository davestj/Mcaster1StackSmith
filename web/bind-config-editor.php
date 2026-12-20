<?php
/**
 * BIND9 Config Editor — edit the named.conf family of files (named.conf,
 * named.conf.options, named.conf.local, named.conf.default-zones, the
 * default db.local/db.127/db.0/db.255 stubs, and any extra files reached
 * via include directives).
 *
 * The TSIG key file (mcaster1-xfr.key) is shown but read-only; key edits
 * go through bind-tsig-keys.php so we never spray secret material into
 * generic config flow.
 */

$page_id = 'cloud-dns';
$page_title = 'BIND Config Editor';

require_once __DIR__ . '/app/inc/bind-shared.php';

bind_handle_ajax([
    'list_files' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/bind/files');
        return ['ok' => true, 'data' => $resp];
    },
    'load' => function (array $p, array $u): array {
        $vp = bind_validate_path((string)($p['path'] ?? ''));
        if (!$vp) return ['ok' => false, 'error' => 'invalid path'];
        $resp = bind_agent('/dns/file?path=' . urlencode($vp));
        return ['ok' => true, 'path' => $vp, 'data' => $resp];
    },
    'save' => function (array $p, array $u): array {
        $vp = bind_validate_path((string)($p['path'] ?? ''));
        if (!$vp) return ['ok' => false, 'error' => 'invalid path'];
        // Refuse to write the TSIG key file from this generic page.
        if (preg_match('#/[a-z0-9_\-]+\.key$#i', $vp)) {
            return ['ok' => false, 'error' => 'TSIG key files are read-only here — use bind-tsig-keys.php'];
        }
        $content = (string)($p['content'] ?? '');
        if ($content === '') return ['ok' => false, 'error' => 'empty content'];
        $reload = !empty($p['reload']);
        $body = ['path' => $vp, 'content' => $content, 'reload' => $reload];
        $resp = bind_agent('/dns/file', 'PUT', $body);
        return ['ok' => true, 'data' => $resp];
    },
    'checkconf' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/checkconf');
        return ['ok' => true, 'data' => $resp];
    },
    'reload' => function (array $p, array $u): array {
        $resp = bind_agent('/dns/reload', 'POST', []);
        return ['ok' => true, 'data' => $resp];
    },
]);

require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth();
if (!$user) return;
$icons = bind_icon_set();
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<?php bind_page_header(
    'BIND Config Editor',
    'Edit named.conf and any file reached via include directives. TSIG keys are read-only — use the TSIG Keys page.',
    $icons['config']
); ?>

<div class="card" style="margin-bottom:1rem">
  <div class="card-header" style="display:flex;gap:.5rem;align-items:center">
    <span>File:</span>
    <select id="file-select" class="ec2-input" style="min-width:380px;font-family:var(--mono);font-size:.82rem" onchange="onFileSelect()">
      <option value="">— Loading file list —</option>
    </select>
    <button class="ec2-btn ec2-btn-sm" onclick="loadFiles()">Refresh List</button>
    <span id="file-meta" style="margin-left:auto;font-size:.78rem;color:var(--text-secondary)"></span>
  </div>
</div>

<div style="display:grid;grid-template-columns:2fr 1fr;gap:1rem">
  <div class="card">
    <div class="card-header">
      <span>Contents</span>
      <div style="display:flex;gap:.4rem">
        <button class="ec2-btn ec2-btn-sm" onclick="checkConf()">Validate (named-checkconf)</button>
        <button class="ec2-btn ec2-btn-sm" onclick="saveFile(false)">Save Only</button>
        <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="saveFile(true)">Save + Reload</button>
      </div>
    </div>
    <textarea id="file-content" class="ec2-input" style="width:100%;height:560px;font-family:var(--mono);font-size:.78rem;border-radius:0;border-left:0;border-right:0" placeholder="Pick a file to edit"></textarea>
    <div id="file-status" style="padding:.5rem .75rem;font-size:.78rem;color:var(--text-secondary);border-top:1px solid var(--border-light);background:var(--bg-accent)"></div>
  </div>

  <div>
    <div class="card" style="margin-bottom:1rem">
      <div class="card-header">Validation Output</div>
      <pre id="check-out" style="margin:0;padding:.75rem;font-size:.76rem;max-height:240px;overflow:auto;background:var(--bg-accent)">(no validation run yet)</pre>
    </div>
    <div class="card">
      <div class="card-header">Save Result</div>
      <pre id="save-out" style="margin:0;padding:.75rem;font-size:.76rem;max-height:240px;overflow:auto;background:var(--bg-accent)"></pre>
    </div>
  </div>
</div>

</main>

<script>
let _origContent = '';
let _files = [];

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

async function loadFiles(){
    const r = await dnsPost('list_files');
    const sel = document.getElementById('file-select');
    const data = r.data || {};
    const list = data.files || [];
    _files = list;
    if (!list.length){
        sel.innerHTML = '<option value="">(agent returned no files)</option>';
        return;
    }
    let html = '<option value="">— Choose a file —</option>';
    list.forEach(f => {
        const path = f.path || f;
        const isKey = /\.key$/i.test(path);
        const tag = f.kind ? ' [' + f.kind + ']' : (isKey ? ' [tsig — read-only]' : '');
        html += '<option value="' + esc(path) + '">' + esc(path) + esc(tag) + '</option>';
    });
    sel.innerHTML = html;
}

async function onFileSelect(){
    const path = document.getElementById('file-select').value;
    if (!path){ document.getElementById('file-content').value=''; return; }
    document.getElementById('file-content').value = 'Loading...';
    const r = await dnsPost('load', { path });
    const d = r.data || {};
    const text = d.content != null ? d.content : (d.error ? '/* ' + d.error + ' */' : '');
    document.getElementById('file-content').value = text;
    _origContent = text;
    const meta = (d.size != null ? (d.size + ' bytes') : '') + (d.mode ? ' · mode ' + d.mode : '') + (d.owner ? ' · owner ' + d.owner : '');
    document.getElementById('file-meta').textContent = meta;
    document.getElementById('file-status').textContent = /\.key$/i.test(path) ? 'TSIG key — read-only here' : '✓ Loaded';
}

function getPath(){ return document.getElementById('file-select').value; }

async function checkConf(){
    document.getElementById('check-out').textContent = 'running named-checkconf...';
    const r = await dnsPost('checkconf');
    const d = r.data || {};
    document.getElementById('check-out').textContent = (d.output || d.stdout || JSON.stringify(d, null, 2));
    document.getElementById('check-out').style.color = d.error ? 'var(--red)' : '';
}

async function saveFile(reload){
    const path = getPath();
    if (!path){ alert('Pick a file first'); return; }
    if (/\.key$/i.test(path)){ alert('TSIG key files are read-only here'); return; }
    const content = document.getElementById('file-content').value;
    if (!content.trim()){ alert('Empty content — refusing to save'); return; }
    if (!confirm('Save ' + path + (reload ? ' and rndc reload?' : '?'))) return;
    document.getElementById('save-out').textContent = 'saving...';
    const r = await dnsPost('save', { path, content, reload: reload?'1':'' });
    const d = r.data || {};
    document.getElementById('save-out').textContent = JSON.stringify(d, null, 2);
    document.getElementById('save-out').style.color = d.error ? 'var(--red)' : '';
    if (!d.error) _origContent = content;
}

window.addEventListener('load', loadFiles);
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

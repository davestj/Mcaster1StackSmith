<?php
$page_id = 'vms'; $page_title = 'MC1MI Images';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
$isAdmin = ($user['role'] ?? '') === 'admin';
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="ec2-topbar">
    <h1 class="ec2-title"><svg class="si-title" viewBox="0 0 28 28"><circle cx="14" cy="14" r="11" fill="url(#gTMc1m)"/><circle cx="14" cy="14" r="5.5" fill="none" stroke="#fff" stroke-width="1.8" opacity=".8"/><circle cx="14" cy="14" r="2" fill="#fff"/><defs><linearGradient id="gTMc1m" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#c084fc"/><stop offset="1" stop-color="#7c3aed"/></linearGradient></defs></svg>MC1MIs <span class="ec2-subtitle">(Mcaster1 Machine Images)</span></h1>
</div>

<div class="tabs">
    <button class="tab active" data-tab="list">My MC1MIs</button>
    <button class="tab" data-tab="catalog">MC1MI Catalog</button>
</div>

<div class="card mc1m-tab active" id="mc1m-list">
    <div class="card-header">Registered MC1MI Images
        <span style="font-weight:400;font-size:.78rem;color:var(--text-secondary)">— right-click a row (or the ⋯ button) for actions</span>
        <button class="btn btn-sm btn-ghost" style="float:right" onclick="loadMc1mList()">Refresh</button>
    </div>
    <div id="mc1m-table"><p class="ec2-loading">Loading...</p></div>
</div>

<div class="card mc1m-tab" id="mc1m-catalog">
    <div class="card-header">MC1MI Catalog — Browse by OS Family</div>
    <div id="mc1m-catalog-body"><p class="ec2-loading">Loading...</p></div>
</div>
</main>
</div>

<!-- Right-click context menu -->
<div id="mc1mi-ctx" class="mc1mi-ctx" style="display:none">
    <div class="ci" onclick="ctxLaunch()">▶ Launch instance</div>
    <div class="ci" onclick="ctxDetails()">🔍 View details</div>
    <?php if ($isAdmin): ?>
    <div class="ci" onclick="ctxEdit()">✎ Edit</div>
    <div class="ci" onclick="ctxCopy()">⧉ Copy image</div>
    <div class="ci" id="ctx-encrypt" onclick="ctxEncrypt()">🔒 Encrypt (LUKS)</div>
    <div class="sep"></div>
    <div class="ci danger" onclick="ctxDeregister()">🗑 Deregister</div>
    <?php endif; ?>
</div>

<!-- Details modal -->
<div id="mc1mi-details" class="mc1mi-modal" style="display:none" onclick="if(event.target===this)closeM('mc1mi-details')">
    <div class="mc1mi-modal-box">
        <div class="mc1mi-modal-head"><h3 id="det-title">MC1MI Details</h3><button onclick="closeM('mc1mi-details')">&times;</button></div>
        <div id="det-body" class="mc1mi-detgrid"></div>
    </div>
</div>

<!-- Edit modal -->
<div id="mc1mi-edit" class="mc1mi-modal" style="display:none" onclick="if(event.target===this)closeM('mc1mi-edit')">
    <form class="mc1mi-modal-box" onsubmit="event.preventDefault();saveEdit()">
        <div class="mc1mi-modal-head"><h3>Edit MC1MI</h3><button type="button" onclick="closeM('mc1mi-edit')">&times;</button></div>
        <input type="hidden" id="e-id">
        <label class="ml">Name</label><input id="e-name" class="mi">
        <div style="display:flex;gap:.5rem">
          <div style="flex:1"><label class="ml">OS Family</label><select id="e-osf" class="mi"><option>debian</option><option>ubuntu</option><option>centos</option><option>fedora</option><option>rocky</option><option>alpine</option><option>linux</option><option>windows</option><option>bsd</option></select></div>
          <div style="flex:1"><label class="ml">OS Version</label><input id="e-osv" class="mi"></div>
        </div>
        <div style="display:flex;gap:.5rem">
          <div style="flex:1"><label class="ml">vCPU</label><input id="e-cpu" type="number" min="1" class="mi"></div>
          <div style="flex:1"><label class="ml">RAM (MB)</label><input id="e-mem" type="number" min="256" step="256" class="mi"></div>
          <div style="flex:1"><label class="ml">Disk (GB)</label><input id="e-disk" type="number" min="1" class="mi"></div>
        </div>
        <label class="ml">Default User</label><input id="e-user" class="mi">
        <label class="ml">Description</label><textarea id="e-desc" class="mi" rows="2"></textarea>
        <div style="display:flex;gap:.5rem;margin-top:.7rem"><button type="submit" class="btn btn-primary btn-sm">Save</button><button type="button" class="btn btn-sm btn-ghost" onclick="closeM('mc1mi-edit')">Cancel</button></div>
    </form>
</div>

<script src="/app/js/vms-icons.js"></script>
<script src="/app/js/vms-core.js"></script>
<script>
var ISADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
var mc1miMap = {};        // id -> MC1MI object
var ctxTarget = null;     // current right-click target

document.querySelectorAll('.tabs .tab').forEach(function(btn){
    btn.addEventListener('click', function(){
        document.querySelectorAll('.mc1m-tab').forEach(function(t){ t.classList.remove('active'); });
        document.querySelectorAll('.tabs .tab').forEach(function(t){ t.classList.remove('active'); });
        btn.classList.add('active');
        document.getElementById(btn.dataset.tab === 'catalog' ? 'mc1m-catalog' : 'mc1m-list').classList.add('active');
    });
});

function esc2(s){ return esc(s == null ? '' : String(s)); }

function loadMc1mList(){
    mc1mApi('list').then(function(d){
        mc1miMap = {};
        if (!d || !d.mc1ms || !d.mc1ms.length){
            document.getElementById('mc1m-table').innerHTML = '<p class="ec2-muted" style="padding:1rem">No MC1MI images registered. Bake one with Packer (auto-registers) or register an existing qcow2.</p>';
            return;
        }
        var html = '<table class="ec2-grid"><tr><th>MC1MI ID</th><th>Name</th><th>OS</th><th>Ver</th><th>CPU</th><th>RAM</th><th>Disk</th><th>Enc</th><th>User</th><th></th></tr>';
        d.mc1ms.forEach(function(t){
            mc1miMap[t.id] = t;
            var enc = (t.encrypted == 1 || t.encrypted === true);
            html += '<tr oncontextmenu="showCtx(event,\'' + t.id + '\')" style="cursor:context-menu">'
                + '<td class="ec2-mono">' + esc2(t.mc1m_id) + '</td><td><strong>' + esc2(t.name) + '</strong></td>'
                + '<td>' + esc2(t.os_family) + '</td><td>' + esc2(t.os_version) + '</td>'
                + '<td>' + esc2(t.min_cpu) + '</td><td>' + (t.min_mem_mb/1024).toFixed(1) + 'G</td><td>' + esc2(t.min_disk_gb) + 'G</td>'
                + '<td>' + (enc ? '<span class="ec2-badge" style="background:rgba(34,197,94,.15);color:#22c55e">LUKS</span>' : '<span style="color:var(--text-light)">—</span>') + '</td>'
                + '<td><code>' + esc2(t.default_user) + '</code></td>'
                + '<td><button class="ec2-btn ec2-btn-sm" onclick="showCtxAt(event,\'' + t.id + '\')">⋯</button></td></tr>';
        });
        document.getElementById('mc1m-table').innerHTML = html + '</table>';
    });
}

function loadCatalog(){
    mc1mApi('catalog').then(function(d){
        if (!d || !d.catalog) return;
        var html = '';
        Object.keys(d.catalog).forEach(function(fam){
            html += '<h3 style="margin:1rem 0 .5rem;text-transform:capitalize">' + IC.mc1m + ' ' + esc2(fam) + '</h3>';
            html += '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:.75rem">';
            d.catalog[fam].forEach(function(t){
                mc1miMap[t.id] = t;
                var enc = (t.encrypted == 1 || t.encrypted === true);
                html += '<div class="ec2-form-card" style="padding:1rem;cursor:context-menu" oncontextmenu="showCtx(event,\'' + t.id + '\')">'
                    + '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem">'
                    + '<strong>' + esc2(t.name) + '</strong><span class="ec2-mono" style="font-size:.72rem">' + esc2(t.mc1m_id) + '</span></div>'
                    + '<div style="font-size:.82rem;color:var(--text-secondary);margin-bottom:.5rem">' + esc2(t.os_version || t.os_family) + ' &bull; ' + esc2(t.min_cpu) + ' CPU &bull; ' + (t.min_mem_mb/1024).toFixed(0) + 'G RAM &bull; ' + esc2(t.min_disk_gb) + 'G' + (enc ? ' &bull; 🔒 LUKS' : '') + '</div>'
                    + '<button onclick="location.href=\'vms-launch.php?mc1m=' + encodeURIComponent(t.name) + '\'" class="ec2-btn ec2-btn-sm ec2-btn-primary" style="width:100%;justify-content:center">Launch Instance</button>'
                    + '</div>';
            });
            html += '</div>';
        });
        document.getElementById('mc1m-catalog-body').innerHTML = html || '<p class="ec2-muted">No MC1MIs in catalog</p>';
    });
}

// ── Context menu ──
function positionCtx(x, y){
    var m = document.getElementById('mc1mi-ctx');
    m.style.display = 'block';
    var w = m.offsetWidth, h = m.offsetHeight;
    m.style.left = Math.min(x, window.innerWidth - w - 8) + 'px';
    m.style.top  = Math.min(y + window.scrollY, window.scrollY + window.innerHeight - h - 8) + 'px';
    var encItem = document.getElementById('ctx-encrypt');
    if (encItem) encItem.style.display = (ctxTarget && (ctxTarget.encrypted == 1 || ctxTarget.encrypted === true)) ? 'none' : 'flex';
}
function showCtx(e, id){ e.preventDefault(); ctxTarget = mc1miMap[id]; positionCtx(e.clientX, e.clientY); }
function showCtxAt(e, id){ e.preventDefault(); e.stopPropagation(); ctxTarget = mc1miMap[id]; var r = e.target.getBoundingClientRect(); positionCtx(r.left, r.bottom); }
document.addEventListener('click', function(){ var m = document.getElementById('mc1mi-ctx'); if (m) m.style.display = 'none'; });
document.addEventListener('scroll', function(){ var m = document.getElementById('mc1mi-ctx'); if (m) m.style.display = 'none'; });

// ── Actions ──
function ctxLaunch(){ if (ctxTarget) location.href = 'vms-launch.php?mc1m=' + encodeURIComponent(ctxTarget.name); }

function ctxDetails(){
    var t = ctxTarget; if (!t) return;
    document.getElementById('det-title').textContent = t.name;
    var enc = (t.encrypted == 1 || t.encrypted === true);
    var rows = [
        ['MC1MI ID', t.mc1m_id], ['Name', t.name], ['OS Family', t.os_family], ['OS Version', t.os_version],
        ['Min vCPU', t.min_cpu], ['Min RAM', (t.min_mem_mb/1024).toFixed(1) + ' GB (' + t.min_mem_mb + ' MB)'],
        ['Min Disk', t.min_disk_gb + ' GB'], ['Default User', t.default_user],
        ['Encrypted', enc ? 'Yes (LUKS — KMS: stacksmith-golden-luks)' : 'No'],
        ['qcow2 Path', t.qcow2_path || '— (metadata only, not launchable)'],
        ['Description', t.description || '—'], ['Created', t.created_at]
    ];
    document.getElementById('det-body').innerHTML = rows.map(function(r){
        return '<div class="dk">' + esc2(r[0]) + '</div><div class="dv">' + esc2(r[1]) + '</div>';
    }).join('');
    openM('mc1mi-details');
}

function ctxEdit(){
    var t = ctxTarget; if (!t) return;
    document.getElementById('e-id').value = t.id;
    document.getElementById('e-name').value = t.name || '';
    document.getElementById('e-osf').value = t.os_family || 'linux';
    document.getElementById('e-osv').value = t.os_version || '';
    document.getElementById('e-cpu').value = t.min_cpu || 2;
    document.getElementById('e-mem').value = t.min_mem_mb || 2048;
    document.getElementById('e-disk').value = t.min_disk_gb || 20;
    document.getElementById('e-user').value = t.default_user || '';
    document.getElementById('e-desc').value = t.description || '';
    openM('mc1mi-edit');
}
function saveEdit(){
    var body = {
        id: document.getElementById('e-id').value,
        name: document.getElementById('e-name').value,
        os_family: document.getElementById('e-osf').value,
        os_version: document.getElementById('e-osv').value,
        min_cpu: document.getElementById('e-cpu').value,
        min_mem_mb: document.getElementById('e-mem').value,
        min_disk_gb: document.getElementById('e-disk').value,
        default_user: document.getElementById('e-user').value,
        description: document.getElementById('e-desc').value
    };
    mc1mPost('update', body).then(function(d){
        ssToast(d.message || d.error, d.error ? 'error' : 'success');
        if (!d.error){ closeM('mc1mi-edit'); loadMc1mList(); loadCatalog(); }
    });
}

function ctxCopy(){
    var t = ctxTarget; if (!t) return;
    var name = prompt('Name for the copied MC1MI:', t.name + '-copy');
    if (!name) return;
    ssToast('Copying image…', 'info');
    mc1mPost('copy', { id: t.id, name: name }).then(function(d){
        ssToast(d.message || d.error, d.error ? 'error' : 'success');
        if (!d.error){ loadMc1mList(); loadCatalog(); }
    });
}

function ctxEncrypt(){
    var t = ctxTarget; if (!t) return;
    if (!confirm('LUKS-encrypt "' + t.name + '" with the StackSmith KMS key? This creates a new encrypted MC1MI (may take up to a minute).')) return;
    ssToast('Encrypting image (LUKS)… this can take up to a minute', 'info');
    mc1mPost('encrypt', { id: t.id }).then(function(d){
        ssToast(d.message || d.error, d.error ? 'error' : 'success');
        if (!d.error){ loadMc1mList(); loadCatalog(); }
    });
}

function ctxDeregister(){
    var t = ctxTarget; if (!t) return;
    if (!confirm('Deregister MC1MI "' + t.name + '"? (removes the catalog entry; the qcow2 file is left on disk)')) return;
    mc1mPost('deregister', { id: t.id }).then(function(d){
        ssToast(d.message || d.error, d.error ? 'error' : 'success');
        if (!d.error){ loadMc1mList(); loadCatalog(); }
    });
}

function openM(id){ document.getElementById(id).style.display = 'flex'; }
function closeM(id){ document.getElementById(id).style.display = 'none'; }
</script>

<style>
.mc1m-tab{display:none}.mc1m-tab.active{display:block}
/* Use the app's real theme vars (--bg-white/--text-primary/etc) — these adapt to light/dark. */
.mc1mi-ctx{position:absolute;z-index:3000;min-width:200px;background:var(--bg-white);color:var(--text-primary);border:1px solid var(--border-medium);border-radius:6px;box-shadow:0 8px 24px rgba(0,0,0,.18);padding:.3rem;font-size:.86rem}
.mc1mi-ctx .ci{padding:.5rem .7rem;border-radius:5px;cursor:pointer;display:flex;gap:.55rem;align-items:center;white-space:nowrap;color:var(--text-primary)}
.mc1mi-ctx .ci:hover{background:var(--bg-tertiary)}
.mc1mi-ctx .ci.danger{color:var(--red)}
.mc1mi-ctx .sep{height:1px;background:var(--border-light);margin:.3rem .2rem}
.mc1mi-modal{position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:3100;align-items:center;justify-content:center}
.mc1mi-modal-box{background:var(--bg-white);color:var(--text-primary);border:1px solid var(--border-medium);border-radius:12px;padding:1.2rem;max-width:520px;width:92%;max-height:88vh;overflow:auto}
.mc1mi-modal-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:.8rem}
.mc1mi-modal-head h3{margin:0;color:var(--text-primary)}.mc1mi-modal-head button{background:none;border:none;font-size:1.5rem;cursor:pointer;color:var(--text-secondary)}
.mc1mi-detgrid{display:grid;grid-template-columns:auto 1fr;gap:.4rem .9rem;font-size:.85rem}
.mc1mi-detgrid .dk{color:var(--text-light);white-space:nowrap}.mc1mi-detgrid .dv{word-break:break-all;color:var(--text-primary)}
.ml{font-size:.7rem;color:var(--text-light);text-transform:uppercase;letter-spacing:.03em;display:block;margin:.5rem 0 2px}
.mi{width:100%;padding:.5rem;border:1px solid var(--border-medium);border-radius:4px;font-size:.85rem;background:var(--bg-white);color:var(--text-primary);box-sizing:border-box}
</style>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>loadMc1mList(); loadCatalog();</script>

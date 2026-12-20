<?php $page_id = 'security-kms'; $page_title = 'Key Pairs'; require_once __DIR__ . '/app/inc/header.php'; $user = ss_require_auth(); if (!$user) return; ?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main" style="padding:1rem">
<link rel="stylesheet" href="/app/css/mc1-cloud.css">

<div class="page-header">
    <h1>Key Pairs</h1>
    <p>SSH key pair management — generate, import, and assign keys to VMs.</p>
</div>

<!-- Action bar -->
<div class="ec2-action-bar">
    <div class="ec2-action-left">
        <button class="ec2-btn ec2-btn-primary" onclick="openGenerateModal()">
            <svg class="si-btn" viewBox="0 0 16 16"><line x1="8" y1="3" x2="8" y2="13" stroke="#fff" stroke-width="2" stroke-linecap="round"/><line x1="3" y1="8" x2="13" y2="8" stroke="#fff" stroke-width="2" stroke-linecap="round"/></svg>
            Generate Key Pair
        </button>
        <button class="ec2-btn" onclick="openImportModal()">
            <svg class="si-btn" viewBox="0 0 16 16"><path d="M2 11v2c0 .6.4 1 1 1h10c.6 0 1-.4 1-1v-2" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><polyline points="5 7 8 10 11 7" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><line x1="8" y1="3" x2="8" y2="10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
            Import Public Key
        </button>
        <button class="ec2-btn ec2-btn-sm" onclick="loadKeyPairs()">Refresh</button>
    </div>
    <div class="ec2-action-right">
        <input type="text" class="ec2-filter-input" id="kp-filter" placeholder="Filter key pairs..." oninput="filterKeys()" style="width:220px">
    </div>
</div>

<!-- Key Pair Table -->
<div id="kp-table"><p class="ec2-loading">Loading key pairs...</p></div>

<!-- Expanded Key Detail -->
<div id="kp-detail" style="display:none"></div>

<!-- Generate Key Pair Modal -->
<div id="modal-generate" class="ss-modal" style="display:none" onclick="if(event.target===this)closeGenerateModal()">
    <div class="ss-modal-content" style="max-width:600px">
        <div class="ss-modal-header">
            <h2>Generate Key Pair</h2>
            <button class="ss-modal-close" onclick="closeGenerateModal()">&times;</button>
        </div>
        <div id="gen-form">
            <div class="ec2-form-card" style="border:none;padding:0">
                <div class="ec2-form-row">
                    <label>Name <span style="color:var(--red)">*</span></label>
                    <input type="text" class="ec2-input" id="gen-name" placeholder="my-server-key">
                </div>
                <div class="ec2-form-row">
                    <label>Key Type</label>
                    <select class="ec2-input" id="gen-type">
                        <option value="ed25519" selected>ED25519 (recommended)</option>
                        <option value="rsa">RSA-4096</option>
                        <option value="ecdsa">ECDSA-521</option>
                    </select>
                </div>
                <div class="ec2-form-actions">
                    <button class="ec2-btn ec2-btn-primary" id="btn-generate" onclick="doGenerate()">Generate</button>
                    <button class="ec2-btn" onclick="closeGenerateModal()">Cancel</button>
                    <span id="gen-msg" style="font-size:.78rem;color:var(--text-light)"></span>
                </div>
            </div>
        </div>
        <div id="gen-result" style="display:none">
            <div class="kp-warning-banner kp-warning-red">
                <svg class="kp-warning-icon" viewBox="0 0 20 20"><path d="M10 2L1 18h18L10 2z" fill="#dc2626" opacity=".15"/><path d="M10 2L1 18h18L10 2z" fill="none" stroke="#dc2626" stroke-width="1.5" stroke-linejoin="round"/><line x1="10" y1="8" x2="10" y2="12" stroke="#dc2626" stroke-width="2" stroke-linecap="round"/><circle cx="10" cy="15" r="1" fill="#dc2626"/></svg>
                <strong>Save this private key now.</strong> It will NOT be shown again after you close this dialog.
            </div>
            <div class="ec2-form-row" style="margin-top:1rem">
                <label>Private Key</label>
                <textarea class="kp-terminal-display" id="gen-private-key" rows="12" readonly></textarea>
            </div>
            <div style="display:flex;gap:.5rem;margin-bottom:1rem">
                <button class="ec2-btn ec2-btn-primary" onclick="downloadGeneratedKey()">
                    <svg class="si-btn" viewBox="0 0 16 16"><path d="M2 11v2c0 .6.4 1 1 1h10c.6 0 1-.4 1-1v-2" fill="none" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/><polyline points="5 7 8 10 11 7" fill="none" stroke="#fff" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><line x1="8" y1="3" x2="8" y2="10" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/></svg>
                    Download .pem
                </button>
                <button class="ec2-btn" onclick="copyGeneratedKey()">
                    <svg class="si-btn" viewBox="0 0 16 16"><rect x="5" y="5" width="8" height="8" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/><path d="M3 11V3h8" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg>
                    Copy to Clipboard
                </button>
                <span id="gen-copy-msg" style="font-size:.78rem;color:#16a34a;align-self:center"></span>
            </div>
            <div class="ec2-form-row">
                <label>Public Key</label>
                <textarea class="ec2-input" id="gen-public-key" rows="3" readonly style="font-family:var(--mono);font-size:.78rem;resize:vertical"></textarea>
            </div>
            <div class="ec2-form-row">
                <label>Fingerprint</label>
                <input type="text" class="ec2-input ec2-mono" id="gen-fingerprint" readonly>
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn" onclick="closeGenerateModal()">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Import Public Key Modal -->
<div id="modal-import" class="ss-modal" style="display:none" onclick="if(event.target===this)closeImportModal()">
    <div class="ss-modal-content" style="max-width:540px">
        <div class="ss-modal-header">
            <h2>Import Public Key</h2>
            <button class="ss-modal-close" onclick="closeImportModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <div class="ec2-form-row">
                <label>Name <span style="color:var(--red)">*</span></label>
                <input type="text" class="ec2-input" id="imp-name" placeholder="my-imported-key">
            </div>
            <div class="ec2-form-row">
                <label>Public Key <span style="color:var(--red)">*</span></label>
                <textarea class="ec2-input" id="imp-pubkey" rows="5" placeholder="Paste ssh-ed25519, ssh-rsa, or ecdsa-sha2-* public key here..." style="font-family:var(--mono);font-size:.78rem;resize:vertical"></textarea>
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn ec2-btn-primary" onclick="doImport()">Import</button>
                <button class="ec2-btn" onclick="closeImportModal()">Cancel</button>
                <span id="imp-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </div>
    </div>
</div>

<style>
/* ── Key Type Badges ── */
.kp-type-badge {
    display:inline-flex; align-items:center; gap:.25rem; padding:2px 8px; border-radius:10px;
    font-size:.7rem; font-weight:600; text-transform:uppercase; letter-spacing:.03em;
}
.kp-type-ed25519 { background:rgba(139,92,246,.1); color:#7c3aed; }
.kp-type-rsa { background:rgba(59,130,246,.1); color:#2563eb; }
.kp-type-ecdsa { background:rgba(34,197,94,.1); color:#16a34a; }

/* ── Warning Banners ── */
.kp-warning-banner {
    display:flex; align-items:center; gap:.75rem; padding:.85rem 1rem; border-radius:6px;
    font-size:.84rem; line-height:1.4;
}
.kp-warning-red {
    background:rgba(220,38,38,.06); border:1px solid rgba(220,38,38,.2); color:#991b1b;
}
.kp-warning-amber {
    background:rgba(245,158,11,.06); border:1px solid rgba(245,158,11,.2); color:#92400e;
}
.kp-warning-icon { width:24px; height:24px; flex-shrink:0; }

/* ── Terminal-style Private Key Display ── */
.kp-terminal-display {
    width:100%; box-sizing:border-box; padding:.75rem; font-family:var(--mono); font-size:.76rem;
    line-height:1.5; background:#0f172a; color:#e2e8f0; border:1px solid #334155;
    border-radius:6px; resize:vertical; white-space:pre; overflow-x:auto;
}
.kp-terminal-display::selection { background:#475569; }

/* ── Key Icon ── */
.kp-icon-key {
    display:inline-flex; align-items:center; justify-content:center;
    width:32px; height:32px; border-radius:8px; background:rgba(139,92,246,.1); flex-shrink:0;
}

/* ── Fingerprint Mono ── */
.kp-fingerprint { font-family:var(--mono); font-size:.76rem; color:var(--text-secondary); }

/* ── Detail Panel ── */
.kp-detail-panel {
    border:1px solid var(--border-light); border-radius:8px; background:var(--bg-white);
    margin-top:1rem; overflow:hidden;
}
.kp-detail-header {
    display:flex; justify-content:space-between; align-items:center;
    padding:.75rem 1rem; border-bottom:1px solid var(--border-light); background:var(--bg-tertiary);
}
.kp-detail-header h3 { margin:0; font-size:.95rem; display:flex; align-items:center; gap:.5rem; }
.kp-detail-body { padding:1rem; }
.kp-detail-row {
    display:flex; gap:1rem; margin-bottom:.75rem; align-items:flex-start;
}
.kp-detail-label {
    font-size:.72rem; font-weight:600; text-transform:uppercase; letter-spacing:.05em;
    color:var(--text-light); margin-bottom:.2rem; display:block;
}
.kp-detail-value { font-size:.84rem; color:var(--text-primary); word-break:break-all; }
.kp-pubkey-display {
    width:100%; box-sizing:border-box; padding:.5rem; font-family:var(--mono); font-size:.74rem;
    background:var(--bg-tertiary); border:1px solid var(--border-light); border-radius:4px;
    resize:vertical; color:var(--text-primary);
}

/* ── VM Assignment Badges ── */
.kp-vm-badge {
    display:inline-flex; align-items:center; gap:.25rem; padding:2px 8px; border-radius:10px;
    font-size:.7rem; font-weight:600; background:rgba(6,182,212,.1); color:#0891b2; margin:.15rem .25rem .15rem 0;
}
</style>

<script src="/app/js/vms-icons.js"></script>
<script>
var KP_API = '/api/key-pairs/v1/index.php';
var allKeys = [];
var expandedKeyId = null;
var generatedKeyData = null;

// ── Key Icon SVG ──
var IC_KEY = '<svg viewBox="0 0 24 24" width="20" height="20"><path d="M15 2a6 6 0 00-5.47 8.44L2 18v3h3v-2h2v-2h2l1.53-1.53A6 6 0 1015 2zm2 6a2 2 0 11-4 0 2 2 0 014 0z" fill="none" stroke="#7c3aed" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';

// ── API Helpers ──
function kpApi(action, params) {
    var url = KP_API + '?action=' + action;
    if (params) Object.keys(params).forEach(function(k) {
        url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
    });
    return fetch(url, {credentials:'same-origin'}).then(function(r) { return r.json(); });
}

function kpPost(action, body) {
    return fetch(KP_API + '?action=' + action, {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
        body: JSON.stringify(body),
        credentials: 'same-origin'
    }).then(function(r) { return r.json(); });
}

function esc(s) {
    var d = document.createElement('div');
    d.textContent = s || '';
    return d.innerHTML;
}

function formatDate(d) {
    if (!d) return '-';
    try {
        var dt = new Date(d);
        return dt.toLocaleDateString('en-US', {year:'numeric', month:'short', day:'numeric'});
    } catch(e) { return d; }
}

function typeBadge(keyType) {
    var label = (keyType || 'unknown').toUpperCase();
    var cls = 'kp-type-' + (keyType || 'rsa');
    return '<span class="kp-type-badge ' + cls + '">' + esc(label) + '</span>';
}

// ── Load Key Pairs ──
function loadKeyPairs() {
    document.getElementById('kp-table').innerHTML = '<p class="ec2-loading">Loading key pairs...</p>';
    document.getElementById('kp-detail').style.display = 'none';
    expandedKeyId = null;

    kpApi('list').then(function(d) {
        if (!d || !d.keys) {
            document.getElementById('kp-table').innerHTML = '<p class="ec2-empty">Failed to load key pairs.</p>';
            return;
        }
        allKeys = d.keys;
        renderKeys(allKeys);
    }).catch(function() {
        document.getElementById('kp-table').innerHTML = '<p class="ec2-empty">Error connecting to API.</p>';
    });
}

function renderKeys(keys) {
    if (!keys.length) {
        document.getElementById('kp-table').innerHTML = '<div class="ec2-empty">No key pairs yet. Click <strong>Generate Key Pair</strong> or <strong>Import Public Key</strong> to get started.</div>';
        return;
    }

    var html = '<div class="ec2-grid-container"><table class="ec2-grid">'
        + '<tr><th style="width:32px"></th><th>Name</th><th>Type</th><th>Fingerprint</th><th>Bits</th><th>VMs</th><th>Created</th><th>Actions</th></tr>';

    keys.forEach(function(k) {
        var vmLabel = (k.vm_count || 0) + ' VM' + ((k.vm_count || 0) !== 1 ? 's' : '');
        html += '<tr class="ec2-row" onclick="toggleKeyDetail(' + k.id + ')" data-name="' + esc(k.name) + '">'
            + '<td class="kp-icon-cell"><span class="kp-icon-key">' + IC_KEY + '</span></td>'
            + '<td><strong>' + esc(k.name) + '</strong></td>'
            + '<td>' + typeBadge(k.key_type) + '</td>'
            + '<td class="kp-fingerprint">' + esc(k.fingerprint) + '</td>'
            + '<td>' + esc(String(k.key_bits || '-')) + '</td>'
            + '<td><span class="kp-vm-badge">' + esc(vmLabel) + '</span></td>'
            + '<td style="font-size:.78rem;color:var(--text-light)">' + esc(formatDate(k.created_at)) + '</td>'
            + '<td onclick="event.stopPropagation()">'
            +   '<div style="display:flex;gap:.3rem">'
            +     '<button class="ec2-btn ec2-btn-sm" onclick="downloadKey(' + k.id + ',\'' + esc(k.name).replace(/'/g, "\\'") + '\')" title="Download private key from Vault">'
            +       '<svg class="si-btn" viewBox="0 0 16 16"><path d="M2 11v2c0 .6.4 1 1 1h10c.6 0 1-.4 1-1v-2" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><polyline points="5 7 8 10 11 7" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/><line x1="8" y1="3" x2="8" y2="10" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg>'
            +       ' Download'
            +     '</button>'
            +     '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteKey(' + k.id + ',\'' + esc(k.name).replace(/'/g, "\\'") + '\')" title="Delete key pair">Delete</button>'
            +   '</div>'
            + '</td>'
            + '</tr>';
    });
    html += '</table></div>';
    document.getElementById('kp-table').innerHTML = html;
}

// ── Filter ──
function filterKeys() {
    var q = (document.getElementById('kp-filter').value || '').toLowerCase();
    if (!q) { renderKeys(allKeys); return; }
    var filtered = allKeys.filter(function(k) {
        return (k.name || '').toLowerCase().indexOf(q) !== -1
            || (k.fingerprint || '').toLowerCase().indexOf(q) !== -1
            || (k.key_type || '').toLowerCase().indexOf(q) !== -1;
    });
    renderKeys(filtered);
}

// ── Key Detail (expand) ──
function toggleKeyDetail(id) {
    if (expandedKeyId === id) {
        document.getElementById('kp-detail').style.display = 'none';
        expandedKeyId = null;
        return;
    }
    expandedKeyId = id;
    var detail = document.getElementById('kp-detail');
    detail.style.display = 'block';
    detail.innerHTML = '<p class="ec2-loading">Loading key details...</p>';

    kpApi('get', {id: id}).then(function(k) {
        if (!k || k.error) {
            detail.innerHTML = '<p class="ec2-empty">Failed to load key details.</p>';
            return;
        }
        renderKeyDetail(k);
    });
}

function renderKeyDetail(k) {
    var assignments = k.assignments || [];
    var html = '<div class="kp-detail-panel">';

    // Header
    html += '<div class="kp-detail-header">'
        + '<h3><span class="kp-icon-key">' + IC_KEY + '</span> ' + esc(k.name)
        + ' <span style="font-weight:400;font-size:.82rem;color:var(--text-light)">' + typeBadge(k.key_type) + '</span></h3>'
        + '<button class="ec2-btn ec2-btn-sm" onclick="toggleKeyDetail(' + k.id + ')">Close</button>'
        + '</div>';

    html += '<div class="kp-detail-body">';

    // Public Key
    html += '<div style="margin-bottom:1rem">'
        + '<span class="kp-detail-label">Public Key</span>'
        + '<textarea class="kp-pubkey-display" rows="3" readonly>' + esc(k.public_key) + '</textarea>'
        + '</div>';

    // Fingerprint + Vault path row
    html += '<div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-bottom:1rem">'
        + '<div>'
        + '<span class="kp-detail-label">Fingerprint</span>'
        + '<div class="kp-fingerprint" style="font-size:.82rem">' + esc(k.fingerprint) + '</div>'
        + '</div>'
        + '<div>'
        + '<span class="kp-detail-label">Vault Storage Path</span>'
        + '<div class="ec2-mono" style="font-size:.78rem;color:var(--text-secondary)">' + esc(k.vault_path || '-') + '</div>'
        + '</div>'
        + '</div>';

    // VM Assignments
    html += '<div style="border-top:1px solid var(--border-light);padding-top:1rem">'
        + '<span class="kp-detail-label">VM Assignments (' + assignments.length + ')</span>';

    if (assignments.length) {
        html += '<div style="margin-top:.5rem;display:flex;flex-wrap:wrap;gap:.25rem">';
        assignments.forEach(function(a) {
            html += '<span class="kp-vm-badge">' + esc(a.vm_name || a.resource_id || 'unknown') + '</span>';
        });
        html += '</div>';
    } else {
        html += '<p style="font-size:.82rem;color:var(--text-light);margin:.5rem 0 0">Not assigned to any VMs.</p>';
    }
    html += '</div>';

    html += '</div>'; // detail body
    html += '</div>'; // detail panel

    document.getElementById('kp-detail').innerHTML = html;
}

// ── Generate Modal ──
function openGenerateModal() {
    document.getElementById('gen-form').style.display = 'block';
    document.getElementById('gen-result').style.display = 'none';
    document.getElementById('gen-name').value = '';
    document.getElementById('gen-type').value = 'ed25519';
    document.getElementById('gen-msg').textContent = '';
    document.getElementById('btn-generate').disabled = false;
    generatedKeyData = null;
    document.getElementById('modal-generate').style.display = 'flex';
}

function closeGenerateModal() {
    document.getElementById('modal-generate').style.display = 'none';
    if (generatedKeyData) {
        generatedKeyData = null;
        loadKeyPairs();
    }
}

function doGenerate() {
    var name = document.getElementById('gen-name').value.trim();
    var keyType = document.getElementById('gen-type').value;
    var msgEl = document.getElementById('gen-msg');

    if (!name) { msgEl.textContent = 'Name is required.'; msgEl.style.color = 'var(--red)'; return; }

    document.getElementById('btn-generate').disabled = true;
    msgEl.textContent = 'Generating key pair...';
    msgEl.style.color = 'var(--text-light)';

    kpPost('generate', {name: name, key_type: keyType}).then(function(r) {
        if (r && r.ok) {
            generatedKeyData = r;
            document.getElementById('gen-form').style.display = 'none';
            document.getElementById('gen-private-key').value = r.private_key || '';
            document.getElementById('gen-public-key').value = r.public_key || '';
            document.getElementById('gen-fingerprint').value = r.fingerprint || '';
            document.getElementById('gen-result').style.display = 'block';
        } else {
            msgEl.textContent = (r && r.error) || 'Generation failed.';
            msgEl.style.color = 'var(--red)';
            document.getElementById('btn-generate').disabled = false;
        }
    }).catch(function() {
        msgEl.textContent = 'Error connecting to API.';
        msgEl.style.color = 'var(--red)';
        document.getElementById('btn-generate').disabled = false;
    });
}

function downloadGeneratedKey() {
    if (!generatedKeyData) return;
    triggerDownload(generatedKeyData.name + '.pem', generatedKeyData.private_key);
}

function copyGeneratedKey() {
    var textarea = document.getElementById('gen-private-key');
    textarea.select();
    textarea.setSelectionRange(0, 99999);
    navigator.clipboard.writeText(textarea.value).then(function() {
        document.getElementById('gen-copy-msg').textContent = 'Copied!';
        setTimeout(function() { document.getElementById('gen-copy-msg').textContent = ''; }, 2000);
    }).catch(function() {
        document.execCommand('copy');
        document.getElementById('gen-copy-msg').textContent = 'Copied!';
        setTimeout(function() { document.getElementById('gen-copy-msg').textContent = ''; }, 2000);
    });
}

// ── Import Modal ──
function openImportModal() {
    document.getElementById('imp-name').value = '';
    document.getElementById('imp-pubkey').value = '';
    document.getElementById('imp-msg').textContent = '';
    document.getElementById('modal-import').style.display = 'flex';
}

function closeImportModal() {
    document.getElementById('modal-import').style.display = 'none';
}

function doImport() {
    var name = document.getElementById('imp-name').value.trim();
    var pubkey = document.getElementById('imp-pubkey').value.trim();
    var msgEl = document.getElementById('imp-msg');

    if (!name) { msgEl.textContent = 'Name is required.'; msgEl.style.color = 'var(--red)'; return; }
    if (!pubkey) { msgEl.textContent = 'Public key is required.'; msgEl.style.color = 'var(--red)'; return; }
    if (!pubkey.match(/^(ssh-ed25519|ssh-rsa|ecdsa-sha2)/)) {
        msgEl.textContent = 'Key must start with ssh-ed25519, ssh-rsa, or ecdsa-sha2-*';
        msgEl.style.color = 'var(--red)';
        return;
    }

    kpPost('import', {name: name, public_key: pubkey}).then(function(r) {
        if (r && r.ok) {
            closeImportModal();
            loadKeyPairs();
        } else {
            msgEl.textContent = (r && r.error) || 'Import failed.';
            msgEl.style.color = 'var(--red)';
        }
    }).catch(function() {
        msgEl.textContent = 'Error connecting to API.';
        msgEl.style.color = 'var(--red)';
    });
}

// ── Download Private Key (from Vault) ──
function downloadKey(id, name) {
    if (!confirm('This will read the private key from Vault. Continue?')) return;

    kpApi('download', {id: id}).then(function(r) {
        if (r && r.private_key) {
            triggerDownload((r.name || name) + '.pem', r.private_key);
        } else {
            alert((r && r.error) || 'Private key not available.');
        }
    }).catch(function() {
        alert('Error connecting to API.');
    });
}

function triggerDownload(filename, content) {
    var blob = new Blob([content], {type: 'application/x-pem-file'});
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
}

// ── Delete Key Pair ──
function deleteKey(id, name) {
    if (!confirm('Delete key pair "' + name + '"? This cannot be undone.')) return;
    kpPost('delete', {id: id}).then(function(r) {
        if (r && r.ok) {
            if (expandedKeyId === id) {
                document.getElementById('kp-detail').style.display = 'none';
                expandedKeyId = null;
            }
            loadKeyPairs();
        } else {
            alert((r && r.error) || 'Delete failed.');
        }
    });
}
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>loadKeyPairs();</script>

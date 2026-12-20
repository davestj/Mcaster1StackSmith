<?php
$page_id = 'dns'; $page_title = 'DNS Zone Management';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>
<main class="ec2-main">

<!-- ===== TOP BAR ===== -->
<div class="ec2-topbar">
    <h1 class="ec2-title"><svg class="si-title" viewBox="0 0 28 28"><circle cx="14" cy="14" r="11" fill="none" stroke="url(#gDnsZ)" stroke-width="2.2"/><ellipse cx="14" cy="14" rx="5" ry="11" fill="none" stroke="url(#gDnsZ)" stroke-width="1.6"/><line x1="3" y1="14" x2="25" y2="14" stroke="url(#gDnsZ)" stroke-width="1.4"/><line x1="3" y1="9" x2="25" y2="9" stroke="url(#gDnsZ)" stroke-width=".9" opacity=".5"/><line x1="3" y1="19" x2="25" y2="19" stroke="url(#gDnsZ)" stroke-width=".9" opacity=".5"/><defs><linearGradient id="gDnsZ" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs></svg>DNS Zone Management <span class="ec2-count" id="zone-count">(0)</span></h1>
    <button class="ec2-btn ec2-btn-sm" style="margin-left:auto" onclick="loadAllZones()">Refresh</button>
    <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="openModal('modal-create-zone')">Create Zone</button>
</div>

<!-- ===== TABS ===== -->
<div class="tabs" id="dns-tabs">
    <button class="tab active" data-tab="zones">All Zones</button>
    <button class="tab" data-tab="browse">Browse Records</button>
    <button class="tab" data-tab="add">Add Record</button>
    <button class="tab" data-tab="import">Bulk Import</button>
</div>

<!-- ===== ALL ZONES TAB ===== -->
<div class="dns-zone-tab active" id="ztab-zones">
    <div class="ec2-grid-container">
        <div id="zones-list"><p class="ec2-loading">Loading zones...</p></div>
    </div>
</div>

<!-- ===== BROWSE RECORDS TAB ===== -->
<div class="dns-zone-tab" id="ztab-browse">
    <div class="ec2-action-bar">
        <div class="ec2-action-left">
            <select id="browse-zone-select" class="ec2-input" style="width:280px" onchange="loadRecords()">
                <option value="">-- Select Zone --</option>
            </select>
            <button class="ec2-btn ec2-btn-sm" onclick="loadRecords()">Refresh</button>
        </div>
        <div class="ec2-action-right">
            <button class="ec2-btn ec2-btn-sm" onclick="exportZone()">Export Zone</button>
        </div>
    </div>
    <div class="ec2-grid-container" style="margin-top:.5rem">
        <div id="records-table"><p class="ec2-loading">Select a zone to browse records</p></div>
    </div>
</div>

<!-- ===== ADD RECORD TAB ===== -->
<div class="dns-zone-tab" id="ztab-add">
    <div class="ec2-form-card">
        <h3 style="margin-bottom:.75rem;font-size:.95rem;font-weight:700">Add DNS Record</h3>
        <form id="form-add-record" onsubmit="addRecord(event)">
            <div class="ec2-form-row-3">
                <div>
                    <label>Zone</label>
                    <select id="add-zone" class="ec2-input" required></select>
                </div>
                <div>
                    <label>Hostname</label>
                    <input type="text" id="add-name" class="ec2-input" required placeholder="myhost">
                </div>
                <div>
                    <label>Type</label>
                    <select id="add-type" class="ec2-input">
                        <option>A</option><option>AAAA</option><option>CNAME</option><option>MX</option>
                        <option>TXT</option><option>SRV</option><option>NS</option><option>PTR</option><option>CAA</option>
                    </select>
                </div>
            </div>
            <div class="ec2-form-row-3">
                <div>
                    <label>Data / Value</label>
                    <input type="text" id="add-data" class="ec2-input" required placeholder="10.3.3.100">
                </div>
                <div>
                    <label>TTL (seconds)</label>
                    <input type="number" id="add-ttl" class="ec2-input" value="300" min="60">
                </div>
                <div class="ec2-form-actions" style="margin-top:0;align-items:flex-end">
                    <button type="submit" class="ec2-btn ec2-btn-primary" style="width:100%">Add Record</button>
                </div>
            </div>
        </form>
        <div id="add-result" style="margin-top:.5rem"></div>
    </div>
</div>

<!-- ===== BULK IMPORT TAB ===== -->
<div class="dns-zone-tab" id="ztab-import">
    <div class="ec2-form-card">
        <h3 style="margin-bottom:.75rem;font-size:.95rem;font-weight:700">Bulk Import (BIND Zone File Format)</h3>
        <div class="ec2-form-row">
            <label>Target Zone</label>
            <select id="import-zone" class="ec2-input" style="max-width:320px"></select>
        </div>
        <div class="ec2-form-row">
            <label>Zone Records (one per line)</label>
            <textarea id="import-data" class="ec2-input" rows="12" placeholder="myhost  300  IN  A  10.3.3.100
mail    300  IN  MX 10 mail.example.com.
www     300  IN  CNAME example.com." style="font-family:var(--mono);font-size:.8rem;resize:vertical"></textarea>
        </div>
        <div class="ec2-form-actions">
            <button class="ec2-btn ec2-btn-primary" onclick="bulkImport()">Import Records</button>
            <span id="import-result" style="font-size:.82rem"></span>
        </div>
    </div>
</div>

<!-- ===== EDIT RECORD MODAL ===== -->
<div class="ss-modal" id="modal-edit-record" style="display:none" onclick="if(event.target===this)closeModal('modal-edit-record')">
    <div class="ss-modal-content" style="max-width:520px">
        <div class="ss-modal-header">
            <h2>Edit DNS Record</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-edit-record')">&times;</button>
        </div>
        <form id="form-edit-record" onsubmit="submitEditRecord(event)">
            <input type="hidden" id="edit-zone">
            <input type="hidden" id="edit-name">
            <input type="hidden" id="edit-type">
            <input type="hidden" id="edit-old-data">
            <div class="ec2-form-row">
                <label>Record</label>
                <div id="edit-record-label" style="font-size:.85rem;font-family:var(--mono);color:var(--text-secondary);padding:.3rem 0"></div>
            </div>
            <div class="ec2-form-row">
                <label>Old Value</label>
                <input type="text" id="edit-old-data-display" class="ec2-input" readonly style="background:var(--bg-accent);color:var(--text-secondary)">
            </div>
            <div class="ec2-form-row">
                <label>New Value</label>
                <input type="text" id="edit-new-data" class="ec2-input" required placeholder="New data value">
            </div>
            <div class="ec2-form-row">
                <label>TTL</label>
                <input type="number" id="edit-ttl" class="ec2-input" value="300" min="60">
            </div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Update Record</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-edit-record')">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- ===== CREATE ZONE MODAL ===== -->
<div class="ss-modal" id="modal-create-zone" style="display:none" onclick="if(event.target===this)closeModal('modal-create-zone')">
    <div class="ss-modal-content" style="max-width:480px">
        <div class="ss-modal-header">
            <h2>Create DNS Zone</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-create-zone')">&times;</button>
        </div>
        <form id="form-create-zone" onsubmit="submitCreateZone(event)">
            <div class="ec2-form-row">
                <label>Zone Name</label>
                <input type="text" id="cz-name" class="ec2-input" required placeholder="example.com">
            </div>
            <div class="ec2-form-row-3">
                <div>
                    <label>Type</label>
                    <select id="cz-type" class="ec2-input">
                        <option value="master">Primary (master)</option>
                        <option value="slave">Secondary (slave)</option>
                    </select>
                </div>
                <div>
                    <label>Source</label>
                    <select id="cz-source" class="ec2-input">
                        <option value="bind">BIND</option>
                        <option value="ad">Samba AD</option>
                    </select>
                </div>
                <div></div>
            </div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Create Zone</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-create-zone')">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- ===== DELETE ZONE MODAL ===== -->
<div class="ss-modal" id="modal-delete-zone" style="display:none" onclick="if(event.target===this)closeModal('modal-delete-zone')">
    <div class="ss-modal-content" style="max-width:420px">
        <div class="ss-modal-header">
            <h2>Delete Zone</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-delete-zone')">&times;</button>
        </div>
        <p style="font-size:.88rem;margin-bottom:1rem">Are you sure you want to delete zone <strong id="dz-zone-name"></strong>? This action cannot be undone.</p>
        <input type="hidden" id="dz-zone">
        <input type="hidden" id="dz-source">
        <div class="ec2-form-actions">
            <button class="ec2-btn ec2-btn-danger" onclick="submitDeleteZone()">Delete Zone</button>
            <button class="ec2-btn" onclick="closeModal('modal-delete-zone')">Cancel</button>
        </div>
    </div>
</div>

<script src="/app/js/vms-icons.js"></script>
<script src="/app/js/vms-core.js"></script>
<script>
var DNS_API = '/api/dns/v1/index.php';
var _allZones = [];

// ── API Helpers ──

function dnsGet(action, params) {
    var url = DNS_API + '?action=' + encodeURIComponent(action);
    if (params) Object.keys(params).forEach(function(k) { url += '&' + k + '=' + encodeURIComponent(params[k]); });
    return fetch(url, { credentials: 'same-origin', headers: {'X-Requested-With':'XMLHttpRequest'} }).then(function(r) { return r.json(); });
}

function dnsPost(action, body) {
    return fetch(DNS_API + '?action=' + encodeURIComponent(action), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify(body)
    }).then(function(r) { return r.json(); });
}

function dnsPostForm(action, body) {
    return fetch(DNS_API + '?action=' + encodeURIComponent(action), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: Object.keys(body).map(function(k) { return k + '=' + encodeURIComponent(body[k]); }).join('&')
    }).then(function(r) { return r.json(); });
}

// ── Tab Switching ──

document.querySelectorAll('#dns-tabs .tab').forEach(function(btn) {
    btn.addEventListener('click', function() {
        document.querySelectorAll('.dns-zone-tab').forEach(function(t) { t.classList.remove('active'); });
        document.querySelectorAll('#dns-tabs .tab').forEach(function(t) { t.classList.remove('active'); });
        btn.classList.add('active');
        document.getElementById('ztab-' + btn.dataset.tab).classList.add('active');
    });
});

// ── Load All Zones ──

function loadAllZones() {
    document.getElementById('zones-list').innerHTML = '<p class="ec2-loading">Loading zones...</p>';
    dnsGet('zones').then(function(d) {
        if (!d) { document.getElementById('zones-list').innerHTML = '<p class="ec2-empty">Failed to load zones</p>'; return; }
        var allZones = d.zones || [];
        _allZones = allZones;
        document.getElementById('zone-count').textContent = '(' + allZones.length + ')';

        if (allZones.length === 0) {
            document.getElementById('zones-list').innerHTML = '<p class="ec2-empty">No zones found</p>';
            return;
        }

        var html = '<table class="ec2-grid"><tr><th>Zone Name</th><th>Type</th><th>Source</th><th>Records</th><th>Serial</th><th>Actions</th></tr>';
        allZones.forEach(function(z) {
            var name = z.name || z.pszZoneName || '';
            var source = z.source || 'bind';
            var badge = source === 'ad'
                ? '<span class="badge badge-green" style="font-size:.68rem">Samba AD</span>'
                : '<span class="badge badge-amber" style="font-size:.68rem">BIND</span>';
            html += '<tr class="ec2-row" ondblclick="browseZone(\'' + esc(name) + '\')">'
                + '<td><strong>' + esc(name) + '</strong></td>'
                + '<td>' + esc(z.type || 'master') + '</td>'
                + '<td>' + badge + '</td>'
                + '<td>' + (z.record_count || '-') + '</td>'
                + '<td class="ec2-mono" style="font-size:.76rem">' + esc(z.serial || '-') + '</td>'
                + '<td>'
                + '<button class="ec2-btn ec2-btn-sm" onclick="browseZone(\'' + esc(name) + '\')">Browse</button> '
                + '<button class="ec2-btn ec2-btn-sm" onclick="exportZoneByName(\'' + esc(name) + '\')">Export</button> '
                + '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="confirmDeleteZone(\'' + esc(name) + '\',\'' + esc(source) + '\')">Delete</button>'
                + '</td></tr>';
        });
        html += '</table>';
        document.getElementById('zones-list').innerHTML = html;

        // Populate all zone dropdowns
        populateZoneDropdowns(allZones);
    });
}

function populateZoneDropdowns(zones) {
    var selectors = ['browse-zone-select', 'add-zone', 'import-zone'];
    selectors.forEach(function(sid) {
        var sel = document.getElementById(sid);
        if (!sel) return;
        var first = sid === 'browse-zone-select' ? '<option value="">-- Select Zone --</option>' : '';
        sel.innerHTML = first;
        zones.forEach(function(z) {
            var name = z.name || z.pszZoneName || '';
            var src = z.source === 'ad' ? ' [AD]' : '';
            sel.innerHTML += '<option value="' + esc(name) + '">' + esc(name) + src + '</option>';
        });
    });
}

// ── Browse Zone Records ──

function browseZone(zoneName) {
    document.getElementById('browse-zone-select').value = zoneName;
    // Switch to browse tab
    document.querySelectorAll('.dns-zone-tab').forEach(function(t) { t.classList.remove('active'); });
    document.querySelectorAll('#dns-tabs .tab').forEach(function(t) { t.classList.remove('active'); });
    document.getElementById('ztab-browse').classList.add('active');
    document.querySelectorAll('#dns-tabs .tab')[1].classList.add('active');
    loadRecords();
}

function loadRecords() {
    var zone = document.getElementById('browse-zone-select').value;
    if (!zone) return;
    var el = document.getElementById('records-table');
    el.innerHTML = '<p class="ec2-loading">Loading records for ' + esc(zone) + '...</p>';

    dnsGet('records', { zone: zone }).then(function(d) {
        if (!d) { el.innerHTML = '<p class="ec2-empty" style="color:var(--red)">Failed to load records</p>'; return; }

        if (d.records && Array.isArray(d.records) && d.records.length > 0) {
            var html = '<table class="ec2-grid"><tr><th>Name</th><th>TTL</th><th>Type</th><th>Data</th><th>Actions</th></tr>';
            d.records.forEach(function(rec) {
                var typeBadge = recTypeBadge(rec.type);
                html += '<tr>'
                    + '<td><code style="font-size:.78rem">' + esc(rec.name) + '</code></td>'
                    + '<td>' + (rec.ttl || '-') + '</td>'
                    + '<td>' + typeBadge + '</td>'
                    + '<td style="max-width:320px;word-break:break-all"><code style="font-size:.78rem">' + esc(rec.data) + '</code></td>'
                    + '<td style="white-space:nowrap">'
                    + '<button class="ec2-btn ec2-btn-sm" onclick="editRecord(\'' + esc(zone) + '\',\'' + esc(rec.name) + '\',\'' + esc(rec.type) + '\',\'' + escAttr(rec.data) + '\',' + (rec.ttl || 300) + ')">Edit</button> '
                    + '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteRecord(\'' + esc(zone) + '\',\'' + esc(rec.name) + '\',\'' + esc(rec.type) + '\',\'' + escAttr(rec.data) + '\')">Delete</button>'
                    + '</td></tr>';
            });
            html += '</table>';
            html += '<p style="font-size:.72rem;color:var(--text-light);padding:.4rem .65rem">' + d.records.length + ' record(s) in ' + esc(zone) + '</p>';
            el.innerHTML = html;
        } else if (d.raw) {
            el.innerHTML = '<pre class="ec2-pre" style="max-height:500px">' + esc(d.raw) + '</pre>';
        } else {
            el.innerHTML = '<p class="ec2-empty">No records found for ' + esc(zone) + '</p>';
        }
    });
}

function recTypeBadge(type) {
    var colors = { A: 'badge-green', AAAA: 'badge-blue', CNAME: 'badge-purple', MX: 'badge-amber', TXT: 'badge-gray', SRV: 'badge-blue', NS: 'badge-green', PTR: 'badge-gray', SOA: 'badge-red', CAA: 'badge-amber' };
    var cls = colors[type] || 'badge-gray';
    return '<span class="badge ' + cls + '" style="font-size:.68rem">' + esc(type) + '</span>';
}

function escAttr(s) {
    return esc(s || '').replace(/'/g, "\\'").replace(/"/g, '&quot;');
}

// ── Add Record ──

function addRecord(e) {
    e.preventDefault();
    var body = {
        zone: document.getElementById('add-zone').value,
        name: document.getElementById('add-name').value,
        type: document.getElementById('add-type').value,
        data: document.getElementById('add-data').value,
        ttl:  document.getElementById('add-ttl').value
    };
    dnsPost('add-record', body).then(function(d) {
        var el = document.getElementById('add-result');
        if (d.error) {
            el.innerHTML = '<span style="color:var(--red);font-size:.82rem">' + esc(d.error) + '</span>';
            ssToast(d.error, 'error');
        } else {
            el.innerHTML = '<span class="ec2-success" style="font-size:.82rem">' + esc(d.output || 'Record added successfully') + '</span>';
            ssToast('Record added', 'success');
            document.getElementById('add-name').value = '';
            document.getElementById('add-data').value = '';
        }
    });
}

// ── Edit Record ──

function editRecord(zone, name, type, data, ttl) {
    document.getElementById('edit-zone').value = zone;
    document.getElementById('edit-name').value = name;
    document.getElementById('edit-type').value = type;
    document.getElementById('edit-old-data').value = data;
    document.getElementById('edit-old-data-display').value = data;
    document.getElementById('edit-new-data').value = data;
    document.getElementById('edit-ttl').value = ttl || 300;
    document.getElementById('edit-record-label').textContent = name + ' ' + type + ' in ' + zone;
    openModal('modal-edit-record');
}

function submitEditRecord(e) {
    e.preventDefault();
    var body = {
        zone:     document.getElementById('edit-zone').value,
        name:     document.getElementById('edit-name').value,
        type:     document.getElementById('edit-type').value,
        old_data: document.getElementById('edit-old-data').value,
        new_data: document.getElementById('edit-new-data').value,
        ttl:      document.getElementById('edit-ttl').value
    };
    dnsPost('update-record', body).then(function(d) {
        closeModal('modal-edit-record');
        if (d.error) {
            ssToast(d.error, 'error');
        } else {
            ssToast('Record updated', 'success');
            loadRecords();
        }
    });
}

// ── Delete Record ──

function deleteRecord(zone, name, type, data) {
    if (!confirm('Delete ' + type + ' record for ' + name + ' (' + data + ')?')) return;
    dnsPost('delete-record', { zone: zone, name: name, type: type, data: data }).then(function(d) {
        if (d.error) {
            ssToast(d.error, 'error');
        } else {
            ssToast('Record deleted', 'success');
            loadRecords();
        }
    });
}

// ── Create Zone ──

function submitCreateZone(e) {
    e.preventDefault();
    var body = {
        zone:   document.getElementById('cz-name').value,
        type:   document.getElementById('cz-type').value,
        source: document.getElementById('cz-source').value
    };
    dnsPost('create-zone', body).then(function(d) {
        closeModal('modal-create-zone');
        if (d.error) {
            ssToast(d.error, 'error');
        } else {
            ssToast('Zone created: ' + body.zone, 'success');
            document.getElementById('cz-name').value = '';
            loadAllZones();
        }
    });
}

// ── Delete Zone ──

function confirmDeleteZone(zone, source) {
    document.getElementById('dz-zone').value = zone;
    document.getElementById('dz-source').value = source;
    document.getElementById('dz-zone-name').textContent = zone;
    openModal('modal-delete-zone');
}

function submitDeleteZone() {
    var zone = document.getElementById('dz-zone').value;
    var source = document.getElementById('dz-source').value;
    dnsPost('delete-zone', { zone: zone, source: source }).then(function(d) {
        closeModal('modal-delete-zone');
        if (d.error) {
            ssToast(d.error, 'error');
        } else {
            ssToast('Zone deleted: ' + zone, 'success');
            loadAllZones();
        }
    });
}

// ── Bulk Import ──

function bulkImport() {
    var zone = document.getElementById('import-zone').value;
    var raw = document.getElementById('import-data').value.trim();
    if (!zone) { ssToast('Select a target zone', 'warn'); return; }
    if (!raw) { ssToast('Paste zone records to import', 'warn'); return; }

    // Parse BIND-style lines into records array
    var lines = raw.split('\n');
    var records = [];
    lines.forEach(function(line) {
        line = line.trim();
        if (!line || line.charAt(0) === ';' || line.charAt(0) === '$') return;
        // Format: name ttl IN type data
        var m = line.match(/^(\S+)\s+(\d+)\s+IN\s+(\S+)\s+(.+)$/i);
        if (m) {
            records.push({ name: m[1], ttl: parseInt(m[2], 10), type: m[3].toUpperCase(), data: m[4].trim() });
            return;
        }
        // Format: name IN type data (no TTL)
        var m2 = line.match(/^(\S+)\s+IN\s+(\S+)\s+(.+)$/i);
        if (m2) {
            records.push({ name: m2[1], ttl: 300, type: m2[2].toUpperCase(), data: m2[3].trim() });
            return;
        }
        // Format: name type data (minimal)
        var m3 = line.match(/^(\S+)\s+(A|AAAA|CNAME|MX|TXT|SRV|NS|PTR|CAA)\s+(.+)$/i);
        if (m3) {
            records.push({ name: m3[1], ttl: 300, type: m3[2].toUpperCase(), data: m3[3].trim() });
        }
    });

    if (records.length === 0) {
        ssToast('No valid records found in input', 'error');
        return;
    }

    var el = document.getElementById('import-result');
    el.textContent = 'Importing ' + records.length + ' records...';

    dnsPost('bulk-add', { zone: zone, records: records }).then(function(d) {
        if (d.error) {
            el.innerHTML = '<span style="color:var(--red)">' + esc(d.error) + '</span>';
            ssToast(d.error, 'error');
        } else {
            var total = d.total || records.length;
            el.innerHTML = '<span class="ec2-success">' + total + ' records imported successfully</span>';
            ssToast(total + ' records imported into ' + zone, 'success');
            document.getElementById('import-data').value = '';
        }
    });
}

// ── Export Zone ──

function exportZone() {
    var zone = document.getElementById('browse-zone-select').value;
    if (!zone) { ssToast('Select a zone first', 'warn'); return; }
    exportZoneByName(zone);
}

function exportZoneByName(zone) {
    dnsGet('records', { zone: zone }).then(function(d) {
        if (!d || !d.records || d.records.length === 0) {
            ssToast('No records to export', 'warn');
            return;
        }
        var text = '; Zone file export: ' + zone + '\n';
        text += '; Exported: ' + new Date().toISOString() + '\n';
        text += '; Records: ' + d.records.length + '\n;\n';
        d.records.forEach(function(rec) {
            text += (rec.name || '@') + '\t' + (rec.ttl || 300) + '\tIN\t' + rec.type + '\t' + rec.data + '\n';
        });
        // Trigger download
        var blob = new Blob([text], { type: 'text/plain' });
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = zone.replace(/\./g, '-') + '.zone';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(a.href);
        ssToast('Zone exported: ' + zone, 'success');
    });
}

// ── Init ──

window.addEventListener('load', loadAllZones);
</script>
<style>
.dns-zone-tab { display:none; }
.dns-zone-tab.active { display:block; }
</style>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

/**
 * vms-core.js — Core API helpers and state management for VM pages
 * JSON-only. No HTML/XML in API responses.
 */

var VMS_API = '/api/vms/v1/index.php';
var MC1M_API = '/api/mc1m/v1/index.php';

// ── API Helpers (JSON-only) ──

function vmApi(action, params) {
    var url = VMS_API + '?action=' + action;
    if (params) Object.keys(params).forEach(function(k) {
        url += '&' + k + '=' + encodeURIComponent(params[k]);
    });
    return fetch(url, {credentials:'same-origin'}).then(function(r){return r.json();}).catch(function(e){console.error('vmApi error:',e);return null;});
}

function vmPost(action, body) {
    return fetch(VMS_API + '?action=' + action, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: Object.keys(body).map(function(k) {
            return k + '=' + encodeURIComponent(body[k]);
        }).join('&')
    }).then(function(r) { return r.json(); });
}

function mc1mApi(action, params) {
    var url = MC1M_API + '?action=' + action;
    if (params) Object.keys(params).forEach(function(k) {
        url += '&' + k + '=' + encodeURIComponent(params[k]);
    });
    return fetch(url, {credentials:'same-origin'}).then(function(r){return r.json();}).catch(function(e){console.error('mc1mApi error:',e);return null;});
}

function mc1mPost(action, body) {
    // The MC1MI API (ApiBase) requires a JSON body — /api/ is 100% JSON, never form-encoded.
    return fetch(MC1M_API + '?action=' + action, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body || {})
    }).then(function(r) { return r.json(); }).catch(function(e) { console.error('mc1mPost error:', e); return { error: 'request failed' }; });
}

// ── State Helpers ──

function stateClass(s) {
    s = (s || '').toLowerCase().replace(/\s/g, '');
    if (s === 'running') return 'ec2-state-running';
    if (s === 'shutoff' || s === 'off') return 'ec2-state-stopped';
    return 'ec2-state-pending';
}

function stateIcon(s) {
    s = (s || '').toLowerCase().replace(/\s/g, '');
    if (s === 'running') return IC.running;
    if (s === 'shutoff' || s === 'off') return IC.stopped;
    if (s === 'paused' || s === 'saved') return IC.paused;
    return IC.pending;
}

function stateLabel(s) {
    s = (s || '').toLowerCase().replace(/\s/g, '');
    if (s === 'running') return 'Running';
    if (s === 'shutoff' || s === 'off') return 'Stopped';
    if (s === 'paused') return 'Paused';
    if (s === 'saved') return 'Saved';
    return s;
}

function platformIcon(t) {
    if (t === 'hyperv') return IC.hyperv;
    if (t === 'vbox') return IC.vbox;
    return IC.kvm;
}

function platformLabel(t) {
    return (t || '').toUpperCase();
}

function genInstanceId(v) {
    return 'mc1-' + (v.name || '').replace(/[^a-z0-9]/gi, '').slice(0, 8).toLowerCase()
        + hashStr(v.name + v.host).toString(16).slice(-6);
}

function hashStr(s) {
    var h = 0;
    for (var i = 0; i < s.length; i++) {
        h = ((h << 5) - h) + s.charCodeAt(i);
        h |= 0;
    }
    return Math.abs(h);
}

// ── Unified VM Action Dispatch ──

function vmDoAction(action, v) {
    var actionMap = {
        kvm: {
            start: 'kvm-start', stop: 'kvm-shutdown', reboot: 'kvm-reboot',
            suspend: 'kvm-suspend', resume: 'kvm-resume', destroy: 'kvm-destroy'
        },
        hyperv: {
            start: 'hv-start', stop: 'hv-stop', reboot: 'hv-restart',
            suspend: 'hv-suspend', resume: 'hv-resume', destroy: 'hv-stop'
        }
    };
    var apiAction = (actionMap[v.type] || actionMap.kvm)[action];
    if (!apiAction) return Promise.resolve({ error: 'unknown action' });

    if (action === 'destroy' && !confirm('Terminate "' + v.name + '"? This cannot be undone.')) {
        return Promise.resolve(null);
    }
    if (action === 'stop' && !confirm('Stop "' + v.name + '"?')) {
        return Promise.resolve(null);
    }

    return vmPost(apiAction, { host: v.host, name: v.name });
}

// ── Modal Helpers ──

function openModal(id) {
    document.getElementById(id).style.display = 'flex';
}

function closeModal(id) {
    document.getElementById(id).style.display = 'none';
}

// ── Shorthand ──
function esc(s) {
    if (typeof ssFmt !== 'undefined' && ssFmt.esc) return ssFmt.esc(s);
    // Fallback if ssFmt not loaded yet
    var d = document.createElement('div');
    d.textContent = s || '';
    return d.innerHTML;
}

// ── ssFmt.bytes if missing ──
if (typeof ssFmt !== 'undefined' && !ssFmt.bytes) {
    ssFmt.bytes = function(b) {
        if (!b) return '-';
        var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
        while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
        return b.toFixed(i > 0 ? 1 : 0) + ' ' + u[i];
    };
}

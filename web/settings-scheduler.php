<?php
$page_id = 'settings'; $page_title = 'Event Scheduler';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">

<div class="page-header">
    <h1>Event Scheduler</h1>
    <p>Schedule and manage tasks across hosts, resource groups, and agents.</p>
</div>

<!-- Quick Stats -->
<div id="task-stats" class="grid-4" style="margin-bottom:1.25rem">
    <div class="stat-card"><div class="label">Total Tasks</div><div class="value" id="stat-total">--</div></div>
    <div class="stat-card"><div class="label">Running</div><div class="value" style="color:#3b82f6" id="stat-running">--</div></div>
    <div class="stat-card"><div class="label">Completed</div><div class="value" style="color:#16a34a" id="stat-completed">--</div></div>
    <div class="stat-card"><div class="label">Failed</div><div class="value" style="color:#dc3545" id="stat-failed">--</div></div>
</div>

<!-- Action bar -->
<div class="ec2-action-bar">
    <div class="ec2-action-left">
        <button class="ec2-btn ec2-btn-primary" onclick="openCreateModal()">
            <svg class="si-btn" viewBox="0 0 16 16"><line x1="8" y1="3" x2="8" y2="13" stroke="#fff" stroke-width="2" stroke-linecap="round"/><line x1="3" y1="8" x2="13" y2="8" stroke="#fff" stroke-width="2" stroke-linecap="round"/></svg>
            Create Task
        </button>
        <button class="ec2-btn ec2-btn-sm" onclick="loadTasks()">Refresh</button>
    </div>
    <div class="ec2-action-right">
        <input type="text" class="ec2-filter-input" id="task-search" placeholder="Search tasks..." oninput="filterTasks()" style="width:220px">
    </div>
</div>

<!-- Status filter tabs -->
<div class="sched-tabs" style="margin-bottom:.75rem">
    <button class="sched-tab active" data-status="" onclick="setStatusFilter(this)">All</button>
    <button class="sched-tab" data-status="pending" onclick="setStatusFilter(this)">Pending</button>
    <button class="sched-tab" data-status="running" onclick="setStatusFilter(this)">Running</button>
    <button class="sched-tab" data-status="completed" onclick="setStatusFilter(this)">Completed</button>
    <button class="sched-tab" data-status="failed" onclick="setStatusFilter(this)">Failed</button>
</div>

<!-- Task Table -->
<div class="ec2-grid-container">
    <table class="ec2-grid" id="task-table">
        <thead>
            <tr>
                <th style="width:36px">Status</th>
                <th>Name</th>
                <th>Type</th>
                <th>Target</th>
                <th>Schedule</th>
                <th>Created</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody id="task-tbody">
            <tr><td colspan="7" class="ec2-loading">Loading tasks...</td></tr>
        </tbody>
    </table>
</div>

<!-- Task Detail Panel (expandable) -->
<div id="task-detail" style="display:none"></div>

<!-- Create Task Modal -->
<div id="modal-create" class="ss-modal" style="display:none" onclick="if(event.target===this)closeCreateModal()">
    <div class="ss-modal-content" style="max-width:560px">
        <div class="ss-modal-header">
            <h2>Create Task</h2>
            <button class="ss-modal-close" onclick="closeCreateModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <!-- Step 1: Name -->
            <div class="ec2-form-row">
                <label>Task Name <span style="color:var(--red)">*</span></label>
                <input type="text" class="ec2-input" id="task-name" placeholder="e.g. Restart web agents">
            </div>

            <!-- Step 2: Type -->
            <div class="ec2-form-row">
                <label>Task Type <span style="color:var(--red)">*</span></label>
                <select class="ec2-input" id="task-type" onchange="togglePayloadField()">
                    <option value="exec">exec — Run command</option>
                    <option value="deploy">deploy — Deploy artifact</option>
                    <option value="profile">profile — Collect host profile</option>
                    <option value="role_add">role_add — Assign role</option>
                    <option value="script">script — Run script</option>
                    <option value="restart_agent">restart_agent — Restart agent</option>
                </select>
            </div>

            <!-- Step 3: Target -->
            <div class="ec2-form-row-3" style="grid-template-columns:1fr 2fr;gap:.75rem">
                <div>
                    <label>Target Type <span style="color:var(--red)">*</span></label>
                    <select class="ec2-input" id="target-type" onchange="loadTargetOptions()">
                        <option value="host">Host</option>
                        <option value="resource_group">Resource Group</option>
                        <option value="all">All Hosts</option>
                    </select>
                </div>
                <div>
                    <label>Target <span style="color:var(--red)">*</span></label>
                    <select class="ec2-input" id="target-id">
                        <option value="">Loading...</option>
                    </select>
                </div>
            </div>

            <!-- Step 4: Payload (for exec type) -->
            <div class="ec2-form-row" id="payload-row">
                <label>Command</label>
                <textarea class="ec2-input" id="task-payload" rows="3" placeholder="e.g. systemctl restart stacksmith-agent" style="font-family:var(--mono);font-size:.82rem;resize:vertical"></textarea>
            </div>

            <!-- Step 5: Schedule -->
            <div class="ec2-form-row">
                <label>Schedule</label>
                <select class="ec2-input" id="schedule-type" onchange="toggleScheduleFields()">
                    <option value="immediate">Immediate</option>
                    <option value="once">One-Time (datetime)</option>
                    <option value="cron">Cron Expression</option>
                </select>
            </div>

            <div class="ec2-form-row" id="schedule-once-row" style="display:none">
                <label>Scheduled Date/Time</label>
                <input type="datetime-local" class="ec2-input" id="scheduled-at">
            </div>

            <div class="ec2-form-row" id="schedule-cron-row" style="display:none">
                <label>Cron Expression</label>
                <input type="text" class="ec2-input" id="cron-expression" placeholder="*/30 * * * *">
                <div class="sched-cron-helper">
                    <span class="sched-cron-ex" onclick="setCron('*/30 * * * *')">Every 30 min</span>
                    <span class="sched-cron-ex" onclick="setCron('0 * * * *')">Hourly</span>
                    <span class="sched-cron-ex" onclick="setCron('0 0 * * *')">Daily midnight</span>
                    <span class="sched-cron-ex" onclick="setCron('0 2 * * *')">Daily 2 AM</span>
                    <span class="sched-cron-ex" onclick="setCron('0 0 * * 0')">Weekly (Sun)</span>
                    <span class="sched-cron-ex" onclick="setCron('0 0 1 * *')">Monthly</span>
                </div>
            </div>

            <div class="ec2-form-actions">
                <button class="ec2-btn ec2-btn-primary" onclick="submitTask()">Create Task</button>
                <button class="ec2-btn" onclick="closeCreateModal()">Cancel</button>
                <span id="modal-create-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </div>
    </div>
</div>

<!-- Task Detail Modal -->
<div id="modal-detail" class="ss-modal" style="display:none" onclick="if(event.target===this)closeDetailModal()">
    <div class="ss-modal-content" style="max-width:760px">
        <div class="ss-modal-header">
            <h2 id="detail-title">Task Detail</h2>
            <button class="ss-modal-close" onclick="closeDetailModal()">&times;</button>
        </div>
        <div id="detail-body"><p class="ec2-loading">Loading...</p></div>
    </div>
</div>

<style>
/* Status tab bar */
.sched-tabs { display:flex; gap:.25rem; }
.sched-tab {
    padding:.35rem .75rem; font-size:.82rem; font-weight:500; border:1px solid var(--border-medium);
    border-radius:4px; background:var(--bg-white); color:var(--text-secondary); cursor:pointer;
    transition:all .12s;
}
.sched-tab:hover { background:var(--bg-tertiary); }
.sched-tab.active { background:var(--primary); color:#fff; border-color:var(--primary); }

/* Status dots */
.sched-status { display:inline-flex; align-items:center; justify-content:center; width:20px; height:20px; }
.sched-dot {
    display:inline-block; width:10px; height:10px; border-radius:50%;
}
.sched-dot-pending { background:#f59e0b; }
.sched-dot-running { background:#3b82f6; animation:sched-pulse 1.2s ease-in-out infinite; }
.sched-dot-completed { background:#16a34a; }
.sched-dot-failed { background:#dc3545; }
.sched-dot-cancelled { background:#9ca3af; }

@keyframes sched-pulse {
    0%, 100% { opacity:1; transform:scale(1); }
    50% { opacity:.5; transform:scale(.8); }
}

/* Status badge (text) */
.sched-badge {
    display:inline-flex; align-items:center; gap:.3rem; padding:2px 8px; border-radius:10px;
    font-size:.72rem; font-weight:600; text-transform:uppercase; letter-spacing:.03em;
}
.sched-badge-pending { background:rgba(245,158,11,.12); color:#d97706; }
.sched-badge-running { background:rgba(59,130,246,.12); color:#2563eb; }
.sched-badge-completed { background:rgba(22,163,74,.12); color:#16a34a; }
.sched-badge-failed { background:rgba(220,53,69,.12); color:#dc3545; }
.sched-badge-cancelled { background:rgba(156,163,175,.15); color:#6b7280; }

/* Task type badge */
.sched-type-badge {
    display:inline-flex; align-items:center; gap:.25rem; padding:2px 8px; border-radius:10px;
    font-size:.7rem; font-weight:600;
}
.sched-type-exec { background:rgba(59,130,246,.1); color:#2563eb; }
.sched-type-deploy { background:rgba(34,197,94,.1); color:#16a34a; }
.sched-type-profile { background:rgba(139,92,246,.1); color:#7c3aed; }
.sched-type-role_add { background:rgba(6,182,212,.1); color:#0891b2; }
.sched-type-script { background:rgba(236,72,153,.1); color:#db2777; }
.sched-type-restart_agent { background:rgba(245,158,11,.1); color:#d97706; }

/* Cron helper */
.sched-cron-helper {
    display:flex; gap:.35rem; flex-wrap:wrap; margin-top:.35rem;
}
.sched-cron-ex {
    display:inline-block; padding:2px 7px; border-radius:3px; font-size:.7rem;
    font-weight:600; background:var(--bg-tertiary); color:var(--text-light); cursor:pointer;
    transition:background .12s, color .12s;
}
.sched-cron-ex:hover { background:var(--primary); color:#fff; }

/* Terminal output blocks */
.sched-terminal {
    background:#1e293b; color:#e2e8f0; font-family:var(--mono); font-size:.78rem;
    padding:.65rem .85rem; border-radius:6px; line-height:1.6; max-height:280px;
    overflow:auto; white-space:pre-wrap; word-break:break-all; margin:.25rem 0;
}

/* Result exit code */
.sched-exit-ok { color:#16a34a; font-weight:700; }
.sched-exit-err { color:#dc3545; font-weight:700; }

/* Detail panel */
.sched-detail-panel {
    border:1px solid var(--border-light); border-radius:8px; background:var(--bg-white);
    overflow:hidden;
}
.sched-detail-header {
    display:flex; justify-content:space-between; align-items:center;
    padding:.75rem 1rem; border-bottom:1px solid var(--border-light); background:var(--bg-tertiary);
}
.sched-detail-header h3 { margin:0; font-size:.95rem; }
.sched-detail-body { padding:1rem; }
.sched-detail-meta {
    display:grid; grid-template-columns:repeat(auto-fill, minmax(180px, 1fr));
    gap:.5rem; margin-bottom:1rem;
}
.sched-detail-meta-item { font-size:.82rem; }
.sched-detail-meta-item .sched-meta-label { font-size:.72rem; text-transform:uppercase; letter-spacing:.03em; color:var(--text-light); font-weight:600; }

/* Row clickable */
#task-tbody tr { cursor:pointer; transition:background .1s; }
#task-tbody tr:hover { background:var(--bg-tertiary); }
</style>

<script src="/app/js/vms-icons.js"></script>
<script>
var TASK_API = '/api/tasks/v1/index.php';
var allTasks = [];
var currentFilter = '';
var searchQuery = '';

// ── API Helpers ──
function taskApi(action, params) {
    var url = TASK_API + '?action=' + action;
    if (params) Object.keys(params).forEach(function(k) {
        url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
    });
    return fetch(url, {credentials:'same-origin'}).then(function(r) { return r.json(); });
}

function taskPost(action, body) {
    var fd = new URLSearchParams();
    Object.keys(body).forEach(function(k) { fd.append(k, body[k]); });
    return fetch(TASK_API + '?action=' + action, {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: fd.toString(),
        credentials: 'same-origin'
    }).then(function(r) { return r.json(); });
}

function esc(s) {
    var d = document.createElement('div');
    d.textContent = s || '';
    return d.innerHTML;
}

// ── Status helpers ──
function statusDot(s) {
    return '<span class="sched-status"><span class="sched-dot sched-dot-' + esc(s) + '"></span></span>';
}

function statusBadge(s) {
    return '<span class="sched-badge sched-badge-' + esc(s) + '">' + esc(s) + '</span>';
}

function typeBadge(t) {
    return '<span class="sched-type-badge sched-type-' + esc(t) + '">' + esc(t) + '</span>';
}

function formatDate(d) {
    if (!d) return '-';
    try {
        var dt = new Date(d);
        return dt.toLocaleDateString('en-US', {year:'numeric', month:'short', day:'numeric'}) + ' ' + dt.toLocaleTimeString('en-US', {hour:'2-digit', minute:'2-digit'});
    } catch(e) { return d; }
}

function formatSchedule(task) {
    if (task.schedule_type === 'cron' && task.cron_expression) return 'cron: ' + task.cron_expression;
    if (task.schedule_type === 'once' && task.scheduled_at) return 'once: ' + formatDate(task.scheduled_at);
    return 'immediate';
}

// ── Load Tasks ──
function loadTasks() {
    document.getElementById('task-tbody').innerHTML = '<tr><td colspan="7" class="ec2-loading">Loading tasks...</td></tr>';
    var params = {};
    if (currentFilter) params.status = currentFilter;

    taskApi('list', params).then(function(d) {
        if (!d || !d.tasks) {
            document.getElementById('task-tbody').innerHTML = '<tr><td colspan="7" class="ec2-empty">Failed to load tasks.</td></tr>';
            return;
        }
        allTasks = d.tasks;
        updateStats(allTasks);
        renderTasks(allTasks);
    }).catch(function() {
        document.getElementById('task-tbody').innerHTML = '<tr><td colspan="7" class="ec2-empty">Error connecting to API.</td></tr>';
    });
}

function updateStats(tasks) {
    var total = tasks.length;
    var running = 0, completed = 0, failed = 0;
    tasks.forEach(function(t) {
        if (t.status === 'running') running++;
        else if (t.status === 'completed') completed++;
        else if (t.status === 'failed') failed++;
    });
    document.getElementById('stat-total').textContent = total;
    document.getElementById('stat-running').textContent = running;
    document.getElementById('stat-completed').textContent = completed;
    document.getElementById('stat-failed').textContent = failed;
}

function renderTasks(tasks) {
    var filtered = tasks;

    // Apply search filter
    if (searchQuery) {
        var q = searchQuery.toLowerCase();
        filtered = filtered.filter(function(t) {
            return (t.name || '').toLowerCase().indexOf(q) !== -1
                || (t.task_type || '').toLowerCase().indexOf(q) !== -1
                || (t.target_id || '').toLowerCase().indexOf(q) !== -1
                || (t.target_type || '').toLowerCase().indexOf(q) !== -1;
        });
    }

    if (!filtered.length) {
        document.getElementById('task-tbody').innerHTML = '<tr><td colspan="7" class="ec2-empty">' + (allTasks.length ? 'No tasks match the current filter.' : 'No tasks yet. Click <strong>Create Task</strong> to get started.') + '</td></tr>';
        return;
    }

    var html = '';
    filtered.forEach(function(t) {
        html += '<tr onclick="openDetailModal(' + t.id + ')">'
            + '<td>' + statusDot(t.status) + '</td>'
            + '<td><strong>' + esc(t.name) + '</strong></td>'
            + '<td>' + typeBadge(t.task_type) + '</td>'
            + '<td class="ec2-mono" style="font-size:.78rem">' + esc(t.target_type) + ':' + esc(t.target_id) + '</td>'
            + '<td style="font-size:.78rem;color:var(--text-secondary)">' + esc(formatSchedule(t)) + '</td>'
            + '<td style="font-size:.78rem;color:var(--text-light)">' + esc(formatDate(t.created_at)) + '</td>'
            + '<td onclick="event.stopPropagation()">'
            + (t.status === 'pending' ? '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="cancelTask(' + t.id + ')">Cancel</button> ' : '')
            + (t.status === 'completed' || t.status === 'failed' ? '<button class="ec2-btn ec2-btn-sm" onclick="rerunTask(' + t.id + ')">Re-run</button>' : '')
            + '</td>'
            + '</tr>';
    });
    document.getElementById('task-tbody').innerHTML = html;
}

// ── Filters ──
function setStatusFilter(el) {
    document.querySelectorAll('.sched-tab').forEach(function(t) { t.classList.remove('active'); });
    el.classList.add('active');
    currentFilter = el.getAttribute('data-status');
    loadTasks();
}

function filterTasks() {
    searchQuery = (document.getElementById('task-search').value || '').trim();
    renderTasks(allTasks);
}

// ── Task Actions ──
function cancelTask(id) {
    if (!confirm('Cancel this task?')) return;
    taskPost('cancel', {id: id}).then(function(r) {
        if (r && r.ok) loadTasks();
        else alert((r && r.error) || 'Cancel failed.');
    });
}

function rerunTask(id) {
    if (!confirm('Re-run this task now?')) return;
    taskPost('run-now', {id: id}).then(function(r) {
        if (r && !r.error) {
            loadTasks();
            openDetailModal(id);
        } else {
            alert((r && r.error) || 'Re-run failed.');
        }
    });
}

// ── Detail Modal ──
function openDetailModal(id) {
    document.getElementById('detail-title').textContent = 'Task Detail';
    document.getElementById('detail-body').innerHTML = '<p class="ec2-loading">Loading task details...</p>';
    document.getElementById('modal-detail').style.display = 'flex';

    taskApi('get', {id: id}).then(function(t) {
        if (!t || t.error) {
            document.getElementById('detail-body').innerHTML = '<p class="ec2-empty">Failed to load task.</p>';
            return;
        }
        renderDetail(t);
    }).catch(function() {
        document.getElementById('detail-body').innerHTML = '<p class="ec2-empty">Error connecting to API.</p>';
    });
}

function closeDetailModal() {
    document.getElementById('modal-detail').style.display = 'none';
}

function renderDetail(t) {
    var results = t.results || [];
    var payload = '{}';
    try { payload = JSON.stringify(JSON.parse(t.payload || '{}'), null, 2); } catch(e) { payload = t.payload || ''; }

    document.getElementById('detail-title').textContent = t.name || 'Task #' + t.id;

    var html = '<div class="sched-detail-panel">';

    // Meta info
    html += '<div class="sched-detail-body">';
    html += '<div class="sched-detail-meta">';
    html += '<div class="sched-detail-meta-item"><div class="sched-meta-label">Status</div>' + statusBadge(t.status) + '</div>';
    html += '<div class="sched-detail-meta-item"><div class="sched-meta-label">Type</div>' + typeBadge(t.task_type) + '</div>';
    html += '<div class="sched-detail-meta-item"><div class="sched-meta-label">Target</div><span class="ec2-mono" style="font-size:.82rem">' + esc(t.target_type) + ':' + esc(t.target_id) + '</span></div>';
    html += '<div class="sched-detail-meta-item"><div class="sched-meta-label">Schedule</div><span style="font-size:.82rem">' + esc(formatSchedule(t)) + '</span></div>';
    html += '<div class="sched-detail-meta-item"><div class="sched-meta-label">Created</div><span style="font-size:.82rem">' + esc(formatDate(t.created_at)) + '</span></div>';
    if (t.started_at) html += '<div class="sched-detail-meta-item"><div class="sched-meta-label">Started</div><span style="font-size:.82rem">' + esc(formatDate(t.started_at)) + '</span></div>';
    if (t.completed_at) html += '<div class="sched-detail-meta-item"><div class="sched-meta-label">Completed</div><span style="font-size:.82rem">' + esc(formatDate(t.completed_at)) + '</span></div>';
    html += '</div>';

    // Payload
    if (payload && payload !== '{}') {
        html += '<div style="margin-bottom:1rem"><div style="font-size:.76rem;font-weight:600;text-transform:uppercase;letter-spacing:.03em;color:var(--text-light);margin-bottom:.3rem">Payload</div>';
        html += '<div class="sched-terminal">' + esc(payload) + '</div></div>';
    }

    // Actions
    html += '<div style="display:flex;gap:.4rem;margin-bottom:1rem">';
    if (t.status === 'completed' || t.status === 'failed') {
        html += '<button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="rerunTask(' + t.id + ')">Re-run Now</button>';
    }
    if (t.status === 'pending') {
        html += '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="cancelTask(' + t.id + ');closeDetailModal()">Cancel Task</button>';
    }
    html += '</div>';

    // Results table
    html += '<div style="border-top:1px solid var(--border-light);padding-top:1rem">';
    html += '<h4 style="font-size:.88rem;margin:0 0 .75rem">Execution Results (' + results.length + ')</h4>';

    if (results.length) {
        results.forEach(function(r) {
            var exitOk = parseInt(r.exit_code) === 0;
            html += '<div style="border:1px solid var(--border-light);border-radius:6px;margin-bottom:.75rem;overflow:hidden">';
            html += '<div style="display:flex;justify-content:space-between;align-items:center;padding:.5rem .75rem;background:var(--bg-tertiary);border-bottom:1px solid var(--border-light)">';
            html += '<strong style="font-size:.84rem">' + esc(r.host_name) + '</strong>';
            html += '<div style="display:flex;align-items:center;gap:.6rem;font-size:.78rem">';
            html += '<span>Exit: <span class="' + (exitOk ? 'sched-exit-ok' : 'sched-exit-err') + '">' + esc(String(r.exit_code)) + '</span></span>';
            if (r.duration_ms) html += '<span style="color:var(--text-light)">' + r.duration_ms + 'ms</span>';
            html += '</div></div>';

            html += '<div style="padding:.5rem .75rem">';
            if (r.stdout) {
                html += '<div style="font-size:.72rem;font-weight:600;text-transform:uppercase;letter-spacing:.03em;color:var(--text-light);margin-bottom:.2rem">stdout</div>';
                html += '<div class="sched-terminal">' + esc(r.stdout) + '</div>';
            }
            if (r.stderr) {
                html += '<div style="font-size:.72rem;font-weight:600;text-transform:uppercase;letter-spacing:.03em;color:var(--text-light);margin-bottom:.2rem;margin-top:.4rem">stderr</div>';
                html += '<div class="sched-terminal" style="border-left:3px solid #dc3545">' + esc(r.stderr) + '</div>';
            }
            if (!r.stdout && !r.stderr) {
                html += '<p style="font-size:.82rem;color:var(--text-light);margin:.25rem 0">No output captured.</p>';
            }
            html += '</div></div>';
        });
    } else {
        html += '<p class="ec2-empty" style="padding:1rem">No results yet.</p>';
    }

    html += '</div>'; // results section
    html += '</div>'; // detail body
    html += '</div>'; // detail panel

    document.getElementById('detail-body').innerHTML = html;
}

// ── Create Task Modal ──
function openCreateModal() {
    document.getElementById('task-name').value = '';
    document.getElementById('task-type').value = 'exec';
    document.getElementById('target-type').value = 'host';
    document.getElementById('task-payload').value = '';
    document.getElementById('schedule-type').value = 'immediate';
    document.getElementById('scheduled-at').value = '';
    document.getElementById('cron-expression').value = '';
    document.getElementById('modal-create-msg').textContent = '';
    togglePayloadField();
    toggleScheduleFields();
    loadTargetOptions();
    document.getElementById('modal-create').style.display = 'flex';
}

function closeCreateModal() {
    document.getElementById('modal-create').style.display = 'none';
}

function togglePayloadField() {
    var type = document.getElementById('task-type').value;
    var row = document.getElementById('payload-row');
    var textarea = document.getElementById('task-payload');

    if (type === 'exec') {
        row.style.display = '';
        textarea.placeholder = 'e.g. systemctl restart stacksmith-agent';
        document.querySelector('#payload-row label').textContent = 'Command';
    } else if (type === 'script') {
        row.style.display = '';
        textarea.placeholder = '#!/bin/bash\n# Script content here...';
        document.querySelector('#payload-row label').textContent = 'Script';
    } else if (type === 'deploy') {
        row.style.display = '';
        textarea.placeholder = '{"artifact":"myapp","version":"1.0.0"}';
        document.querySelector('#payload-row label').textContent = 'Deploy Config (JSON)';
    } else if (type === 'role_add') {
        row.style.display = '';
        textarea.placeholder = '{"role":"webserver"}';
        document.querySelector('#payload-row label').textContent = 'Role Config (JSON)';
    } else {
        row.style.display = 'none';
    }
}

function toggleScheduleFields() {
    var type = document.getElementById('schedule-type').value;
    document.getElementById('schedule-once-row').style.display = type === 'once' ? '' : 'none';
    document.getElementById('schedule-cron-row').style.display = type === 'cron' ? '' : 'none';
}

function setCron(expr) {
    document.getElementById('cron-expression').value = expr;
}

function loadTargetOptions() {
    var targetType = document.getElementById('target-type').value;
    var sel = document.getElementById('target-id');

    if (targetType === 'all') {
        sel.innerHTML = '<option value="all">All agent-enabled hosts</option>';
        sel.disabled = true;
        return;
    }

    sel.disabled = false;
    sel.innerHTML = '<option value="">Loading...</option>';

    if (targetType === 'host') {
        // Fetch hosts from agent API or VMs API
        fetch('/api/vms/v1/index.php?action=hosts', {credentials:'same-origin'}).then(function(r) { return r.json(); }).then(function(d) {
            var hosts = d.hosts || d.data || [];
            if (!hosts.length) {
                sel.innerHTML = '<option value="">No hosts found</option>';
                return;
            }
            var html = '<option value="">Select host...</option>';
            hosts.forEach(function(h) {
                var name = h.name || h.hostname || h.id || '';
                html += '<option value="' + esc(name) + '">' + esc(name) + (h.ip_address ? ' (' + esc(h.ip_address) + ')' : '') + '</option>';
            });
            sel.innerHTML = html;
        }).catch(function() {
            sel.innerHTML = '<option value="">Enter host manually</option>';
            // Fall back to text input behavior
            var input = document.createElement('input');
            input.type = 'text';
            input.className = 'ec2-input';
            input.id = 'target-id';
            input.placeholder = 'Host name (e.g. mc1desktop)';
            sel.parentNode.replaceChild(input, sel);
        });
    } else if (targetType === 'resource_group') {
        fetch('/api/resource-groups/v1/index.php?action=list', {credentials:'same-origin'}).then(function(r) { return r.json(); }).then(function(d) {
            var groups = d.groups || [];
            if (!groups.length) {
                sel.innerHTML = '<option value="">No resource groups found</option>';
                return;
            }
            var html = '<option value="">Select group...</option>';
            groups.forEach(function(g) {
                html += '<option value="' + esc(g.name) + '">' + esc(g.name) + ' (' + (g.member_count || 0) + ' members)</option>';
            });
            sel.innerHTML = html;
        }).catch(function() {
            sel.innerHTML = '<option value="">Error loading groups</option>';
        });
    }
}

function submitTask() {
    var name = document.getElementById('task-name').value.trim();
    var taskType = document.getElementById('task-type').value;
    var targetType = document.getElementById('target-type').value;
    var targetEl = document.getElementById('target-id');
    var targetId = targetEl.value ? targetEl.value.trim() : '';
    var scheduleType = document.getElementById('schedule-type').value;
    var msgEl = document.getElementById('modal-create-msg');

    if (!name) { msgEl.textContent = 'Task name is required.'; msgEl.style.color = 'var(--red)'; return; }
    if (targetType !== 'all' && !targetId) { msgEl.textContent = 'Target is required.'; msgEl.style.color = 'var(--red)'; return; }
    if (targetType === 'all') targetId = 'all';

    // Build payload
    var payloadRaw = document.getElementById('task-payload').value.trim();
    var payload = '{}';
    if (taskType === 'exec' && payloadRaw) {
        payload = JSON.stringify({command: payloadRaw});
    } else if (taskType === 'script' && payloadRaw) {
        payload = JSON.stringify({script: payloadRaw});
    } else if (payloadRaw) {
        // Assume JSON for deploy/role_add
        try { JSON.parse(payloadRaw); payload = payloadRaw; } catch(e) { payload = JSON.stringify({data: payloadRaw}); }
    }

    var body = {
        name: name,
        task_type: taskType,
        target_type: targetType,
        target_id: targetId,
        payload: payload,
        schedule_type: scheduleType
    };

    if (scheduleType === 'once') {
        body.scheduled_at = document.getElementById('scheduled-at').value;
        if (!body.scheduled_at) { msgEl.textContent = 'Scheduled date/time is required.'; msgEl.style.color = 'var(--red)'; return; }
    }
    if (scheduleType === 'cron') {
        body.cron_expression = document.getElementById('cron-expression').value.trim();
        if (!body.cron_expression) { msgEl.textContent = 'Cron expression is required.'; msgEl.style.color = 'var(--red)'; return; }
    }

    msgEl.textContent = 'Creating...';
    msgEl.style.color = 'var(--text-light)';

    taskPost('create', body).then(function(r) {
        if (r && !r.error) {
            closeCreateModal();
            loadTasks();
        } else {
            msgEl.textContent = (r && r.error) || 'Create failed.';
            msgEl.style.color = 'var(--red)';
        }
    }).catch(function() {
        msgEl.textContent = 'Network error.';
        msgEl.style.color = 'var(--red)';
    });
}
</script>

<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>loadTasks();</script>

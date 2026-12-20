<?php
$page_id = 'mc1-notify'; $page_title = 'MC1 Notify';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;

/* ── Inline API handler ── */
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    require_once __DIR__ . '/app/inc/config.php';
    require_once __DIR__ . '/app/inc/traits.db.class.php';

    /* Ensure tables exist */
    $db = ss_db();
    $db->exec("CREATE TABLE IF NOT EXISTS mc1_notify_topics (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL UNIQUE,
        description TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS mc1_notify_subscriptions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        topic_id INT UNSIGNED NOT NULL,
        protocol ENUM('email','webhook','sms') DEFAULT 'email',
        endpoint VARCHAR(500) NOT NULL,
        confirmed TINYINT(1) DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS mc1_notify_messages (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        topic_id INT UNSIGNED NOT NULL,
        subject VARCHAR(200),
        message TEXT,
        delivered INT DEFAULT 0,
        failed INT DEFAULT 0,
        published_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");

    $action = $_GET['api'];

    switch ($action) {
        /* ── Topics ── */
        case 'list-topics':
            $rows = db_rows("SELECT t.*, (SELECT COUNT(*) FROM mc1_notify_subscriptions s WHERE s.topic_id = t.id) AS sub_count,
                             (SELECT COUNT(*) FROM mc1_notify_messages m WHERE m.topic_id = t.id) AS msg_count
                             FROM mc1_notify_topics t ORDER BY t.created_at DESC");
            echo json_encode(['ok' => true, 'topics' => $rows]);
            break;

        case 'create-topic':
            $name = trim($_POST['name'] ?? '');
            $desc = trim($_POST['description'] ?? '');
            if (!$name) { echo json_encode(['ok' => false, 'error' => 'Name is required']); break; }
            $name = preg_replace('/[^a-zA-Z0-9_-]/', '', $name);
            if (!$name) { echo json_encode(['ok' => false, 'error' => 'Invalid topic name']); break; }
            $existing = db_scalar("SELECT id FROM mc1_notify_topics WHERE name = ?", [$name]);
            if ($existing) { echo json_encode(['ok' => false, 'error' => 'Topic already exists']); break; }
            db_run("INSERT INTO mc1_notify_topics (name, description) VALUES (?, ?)", [$name, $desc]);
            echo json_encode(['ok' => true, 'id' => db_last_id()]);
            break;

        case 'delete-topic':
            $id = (int)($_POST['id'] ?? 0);
            if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
            db_run("DELETE FROM mc1_notify_subscriptions WHERE topic_id = ?", [$id]);
            db_run("DELETE FROM mc1_notify_messages WHERE topic_id = ?", [$id]);
            db_run("DELETE FROM mc1_notify_topics WHERE id = ?", [$id]);
            echo json_encode(['ok' => true]);
            break;

        /* ── Subscriptions ── */
        case 'list-subs':
            $tid = (int)($_GET['topic_id'] ?? 0);
            if (!$tid) { echo json_encode(['ok' => false, 'error' => 'topic_id required']); break; }
            $rows = db_rows("SELECT * FROM mc1_notify_subscriptions WHERE topic_id = ? ORDER BY created_at DESC", [$tid]);
            echo json_encode(['ok' => true, 'subscriptions' => $rows]);
            break;

        case 'subscribe':
            $tid      = (int)($_POST['topic_id'] ?? 0);
            $protocol = trim($_POST['protocol'] ?? 'email');
            $endpoint = trim($_POST['endpoint'] ?? '');
            if (!$tid || !$endpoint) { echo json_encode(['ok' => false, 'error' => 'topic_id and endpoint required']); break; }
            if (!in_array($protocol, ['email', 'webhook', 'sms'])) $protocol = 'email';
            db_run("INSERT INTO mc1_notify_subscriptions (topic_id, protocol, endpoint) VALUES (?, ?, ?)", [$tid, $protocol, $endpoint]);
            echo json_encode(['ok' => true, 'id' => db_last_id()]);
            break;

        case 'unsubscribe':
            $id = (int)($_POST['id'] ?? 0);
            if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
            db_run("DELETE FROM mc1_notify_subscriptions WHERE id = ?", [$id]);
            echo json_encode(['ok' => true]);
            break;

        /* ── Publish ── */
        case 'publish':
            $tid     = (int)($_POST['topic_id'] ?? 0);
            $subject = trim($_POST['subject'] ?? '');
            $message = trim($_POST['message'] ?? '');
            if (!$tid || !$message) { echo json_encode(['ok' => false, 'error' => 'topic_id and message required']); break; }

            $topic = db_row("SELECT * FROM mc1_notify_topics WHERE id = ?", [$tid]);
            if (!$topic) { echo json_encode(['ok' => false, 'error' => 'Topic not found']); break; }

            $subs = db_rows("SELECT * FROM mc1_notify_subscriptions WHERE topic_id = ? AND confirmed = 1", [$tid]);
            $delivered = 0;
            $failed    = 0;

            foreach ($subs as $sub) {
                if ($sub['protocol'] === 'email') {
                    $headers = "From: notify@mcaster1.local\r\nContent-Type: text/plain; charset=UTF-8";
                    $ok = @mail($sub['endpoint'], $subject ?: ('[MC1 Notify] ' . $topic['name']), $message, $headers);
                    $ok ? $delivered++ : $failed++;
                } elseif ($sub['protocol'] === 'webhook') {
                    $ch = curl_init($sub['endpoint']);
                    curl_setopt_array($ch, [
                        CURLOPT_POST           => true,
                        CURLOPT_POSTFIELDS     => json_encode(['topic' => $topic['name'], 'subject' => $subject, 'message' => $message]),
                        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT        => 10,
                        CURLOPT_SSL_VERIFYPEER => false,
                    ]);
                    $resp = curl_exec($ch);
                    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    ($code >= 200 && $code < 300) ? $delivered++ : $failed++;
                } else {
                    $failed++;
                }
            }

            db_run("INSERT INTO mc1_notify_messages (topic_id, subject, message, delivered, failed) VALUES (?, ?, ?, ?, ?)",
                [$tid, $subject, $message, $delivered, $failed]);
            echo json_encode(['ok' => true, 'delivered' => $delivered, 'failed' => $failed, 'total' => count($subs)]);
            break;

        /* ── History ── */
        case 'history':
            $tid = isset($_GET['topic_id']) ? (int)$_GET['topic_id'] : null;
            $sql = "SELECT m.*, t.name AS topic_name FROM mc1_notify_messages m
                    LEFT JOIN mc1_notify_topics t ON t.id = m.topic_id";
            $params = [];
            if ($tid) { $sql .= " WHERE m.topic_id = ?"; $params[] = $tid; }
            $sql .= " ORDER BY m.published_at DESC LIMIT 50";
            $rows = db_rows($sql, $params);
            echo json_encode(['ok' => true, 'messages' => $rows]);
            break;

        default:
            echo json_encode(['ok' => false, 'error' => 'Unknown action']);
    }
    exit;
}
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-comms.php'; ?>
<main class="ec2-main" style="padding:1rem">

<div class="page-header">
    <h1>MC1 Notify</h1>
    <p>SNS-style notification topics &mdash; email via Postfix + webhook HTTP POST</p>
</div>

<!-- ── Overview Stats ── -->
<div class="grid-4" style="margin-bottom:1rem">
    <div class="stat-card">
        <div class="stat-value" id="nf-topics">--</div>
        <div class="stat-label">Topics</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" id="nf-subs">--</div>
        <div class="stat-label">Subscriptions</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" id="nf-messages">--</div>
        <div class="stat-label">Messages Sent</div>
    </div>
    <div class="stat-card" style="border-left:3px solid #22c55e">
        <div class="stat-value" id="nf-delivered" style="font-size:1.4rem">0</div>
        <div class="stat-label">Total Delivered</div>
    </div>
</div>

<!-- ── Action Bar ── -->
<div class="ec2-action-bar">
    <div class="ec2-action-left">
        <button class="ec2-btn ec2-btn-primary" onclick="openCreateTopicModal()">
            <svg class="si-btn" viewBox="0 0 16 16"><line x1="8" y1="3" x2="8" y2="13" stroke="#fff" stroke-width="2" stroke-linecap="round"/><line x1="3" y1="8" x2="13" y2="8" stroke="#fff" stroke-width="2" stroke-linecap="round"/></svg>
            Create Topic
        </button>
        <button class="ec2-btn ec2-btn-sm" onclick="loadTopics()">Refresh</button>
    </div>
    <div class="ec2-action-right">
        <input type="text" class="ec2-filter-input" id="nf-filter" placeholder="Filter topics..." oninput="filterTopics()" style="width:220px">
    </div>
</div>

<!-- ── Topics List ── -->
<div id="nf-topic-cards"><p class="ec2-loading">Loading topics...</p></div>

<!-- ── Expanded Topic Detail ── -->
<div id="nf-detail" style="display:none"></div>

<!-- ── Recent Messages ── -->
<h3 style="font-size:.92rem;font-weight:700;margin:1.5rem 0 .65rem;display:flex;align-items:center;gap:.5rem">
    <svg style="width:20px;height:20px" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2"><path d="M12 20V10"/><path d="M18 20V4"/><path d="M6 20v-4"/></svg>
    Recent Notifications
</h3>
<div class="ec2-grid-container">
    <table class="ec2-grid" id="nf-history-table">
        <thead>
            <tr>
                <th>Topic</th>
                <th>Subject</th>
                <th>Delivered</th>
                <th>Failed</th>
                <th>Published</th>
            </tr>
        </thead>
        <tbody id="nf-history-tbody">
            <tr><td colspan="5" class="ec2-loading">Loading history...</td></tr>
        </tbody>
    </table>
</div>

<!-- ── Create Topic Modal ── -->
<div id="modal-create-topic" class="ss-modal" style="display:none" onclick="if(event.target===this)closeCreateTopicModal()">
    <div class="ss-modal-content" style="max-width:480px">
        <div class="ss-modal-header">
            <h2>Create Topic</h2>
            <button class="ss-modal-close" onclick="closeCreateTopicModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <div class="ec2-form-row">
                <label>Topic Name <span style="color:var(--red)">*</span></label>
                <input type="text" class="ec2-input" id="ct-name" placeholder="infra-alerts">
                <span style="font-size:.72rem;color:var(--text-light)">Alphanumeric, hyphens, underscores only</span>
            </div>
            <div class="ec2-form-row">
                <label>Description</label>
                <input type="text" class="ec2-input" id="ct-desc" placeholder="Infrastructure alert notifications">
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn ec2-btn-primary" onclick="createTopic()">Create Topic</button>
                <button class="ec2-btn" onclick="closeCreateTopicModal()">Cancel</button>
                <span id="ct-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </div>
    </div>
</div>

<!-- ── Subscribe Modal ── -->
<div id="modal-subscribe" class="ss-modal" style="display:none" onclick="if(event.target===this)closeSubscribeModal()">
    <div class="ss-modal-content" style="max-width:480px">
        <div class="ss-modal-header">
            <h2>Add Subscriber</h2>
            <button class="ss-modal-close" onclick="closeSubscribeModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <input type="hidden" id="sub-topic-id" value="">
            <div class="ec2-form-row">
                <label>Protocol <span style="color:var(--red)">*</span></label>
                <select class="ec2-input" id="sub-protocol">
                    <option value="email">Email (via Postfix)</option>
                    <option value="webhook">Webhook (HTTP POST)</option>
                    <option value="sms">SMS (future)</option>
                </select>
            </div>
            <div class="ec2-form-row">
                <label>Endpoint <span style="color:var(--red)">*</span></label>
                <input type="text" class="ec2-input" id="sub-endpoint" placeholder="user@domain.com or https://...">
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn ec2-btn-primary" onclick="subscribe()">Subscribe</button>
                <button class="ec2-btn" onclick="closeSubscribeModal()">Cancel</button>
                <span id="sub-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </div>
    </div>
</div>

<!-- ── Publish Modal ── -->
<div id="modal-publish" class="ss-modal" style="display:none" onclick="if(event.target===this)closePublishModal()">
    <div class="ss-modal-content" style="max-width:520px">
        <div class="ss-modal-header">
            <h2 id="publish-title">Publish Notification</h2>
            <button class="ss-modal-close" onclick="closePublishModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <input type="hidden" id="pub-topic-id" value="">
            <div class="ec2-form-row">
                <label>Subject</label>
                <input type="text" class="ec2-input" id="pub-subject" placeholder="Alert: service down">
            </div>
            <div class="ec2-form-row">
                <label>Message <span style="color:var(--red)">*</span></label>
                <textarea class="ec2-input" id="pub-message" rows="5" placeholder="Notification body..."></textarea>
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn ec2-btn-primary" onclick="publishMessage()">Publish</button>
                <button class="ec2-btn" onclick="closePublishModal()">Cancel</button>
                <span id="pub-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </div>
    </div>
</div>

<style>
.nf-topic-card {
    background:var(--bg-white); border:1px solid var(--border-light); border-radius:8px;
    display:flex; overflow:hidden; cursor:pointer; transition:box-shadow .15s, border-color .15s;
}
.nf-topic-card:hover { box-shadow:0 4px 16px rgba(0,0,0,.08); border-color:var(--border-medium); }
.nf-topic-accent { width:6px; flex-shrink:0; }
.nf-topic-body { flex:1; padding:.85rem 1rem; min-width:0; }
.nf-topic-top { display:flex; justify-content:space-between; align-items:flex-start; gap:.5rem; }
.nf-topic-name { font-size:.92rem; font-weight:700; color:var(--text-primary); margin:0; display:flex; align-items:center; gap:.5rem; }
.nf-topic-desc { font-size:.78rem; color:var(--text-secondary); margin:.25rem 0 .5rem; }
.nf-topic-meta { display:flex; gap:.6rem; align-items:center; flex-wrap:wrap; }
.nf-topic-badge {
    display:inline-flex; align-items:center; gap:.25rem; padding:2px 8px; border-radius:10px;
    font-size:.7rem; font-weight:600;
}
.nf-badge-subs { background:rgba(59,130,246,.1); color:#3b82f6; }
.nf-badge-msgs { background:rgba(245,158,11,.1); color:#d97706; }
.nf-topic-actions { display:flex; gap:.3rem; flex-shrink:0; }

.nf-topic-grid {
    display:grid; grid-template-columns:repeat(auto-fill, minmax(360px, 1fr)); gap:.75rem;
}

.nf-detail-panel {
    border:1px solid var(--border-light); border-radius:8px; background:var(--bg-white);
    margin-top:1rem; overflow:hidden;
}
.nf-detail-header {
    display:flex; justify-content:space-between; align-items:center;
    padding:.75rem 1rem; border-bottom:1px solid var(--border-light); background:var(--bg-tertiary);
}
.nf-detail-header h3 { margin:0; font-size:.95rem; }
.nf-detail-body { padding:1rem; }

.nf-proto-badge {
    display:inline-flex; align-items:center; gap:.25rem; padding:2px 8px; border-radius:10px;
    font-size:.68rem; font-weight:600;
}
.nf-proto-email { background:rgba(236,72,153,.1); color:#db2777; }
.nf-proto-webhook { background:rgba(6,182,212,.1); color:#0891b2; }
.nf-proto-sms { background:rgba(139,92,246,.1); color:#7c3aed; }
</style>

<script>
var allTopics = [];
var expandedTopicId = null;

function esc(s) {
    var d = document.createElement('div');
    d.textContent = s || '';
    return d.innerHTML;
}

/* ── API Helpers ── */
function nfApi(action, params) {
    var url = 'mc1-notify.php?api=' + action;
    if (params) Object.keys(params).forEach(function(k) {
        url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
    });
    return fetch(url, {credentials:'same-origin'}).then(function(r) { return r.json(); });
}

function nfPost(action, body) {
    var fd = new URLSearchParams();
    Object.keys(body).forEach(function(k) { fd.append(k, body[k]); });
    return fetch('mc1-notify.php?api=' + action, {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: fd.toString(),
        credentials: 'same-origin'
    }).then(function(r) { return r.json(); });
}

function formatDate(d) {
    if (!d) return '-';
    try {
        var dt = new Date(d);
        return dt.toLocaleDateString('en-US', {year:'numeric', month:'short', day:'numeric', hour:'2-digit', minute:'2-digit'});
    } catch(e) { return d; }
}

/* ── Load Topics ── */
function loadTopics() {
    document.getElementById('nf-topic-cards').innerHTML = '<p class="ec2-loading">Loading topics...</p>';
    document.getElementById('nf-detail').style.display = 'none';
    expandedTopicId = null;

    nfApi('list-topics').then(function(d) {
        if (!d || !d.topics) {
            document.getElementById('nf-topic-cards').innerHTML = '<p class="ec2-empty">Failed to load topics.</p>';
            return;
        }
        allTopics = d.topics;

        /* Update stat cards */
        document.getElementById('nf-topics').textContent = allTopics.length;
        var totalSubs = 0, totalMsgs = 0;
        allTopics.forEach(function(t) {
            totalSubs += parseInt(t.sub_count || 0);
            totalMsgs += parseInt(t.msg_count || 0);
        });
        document.getElementById('nf-subs').textContent = totalSubs;
        document.getElementById('nf-messages').textContent = totalMsgs;

        renderTopics(allTopics);
    }).catch(function() {
        document.getElementById('nf-topic-cards').innerHTML = '<p class="ec2-empty">Error connecting to API.</p>';
    });

    loadHistory();
}

function renderTopics(topics) {
    if (!topics.length) {
        document.getElementById('nf-topic-cards').innerHTML = '<div class="ec2-empty">No topics yet. Click <strong>Create Topic</strong> to get started.</div>';
        return;
    }

    var colors = ['#f59e0b', '#3b82f6', '#ef4444', '#22c55e', '#8b5cf6', '#06b6d4', '#ec4899'];
    var html = '<div class="nf-topic-grid">';
    topics.forEach(function(t, i) {
        var color = colors[i % colors.length];
        html += '<div class="nf-topic-card" onclick="toggleTopicDetail(' + t.id + ')" data-name="' + esc(t.name) + '">'
            + '<div class="nf-topic-accent" style="background:' + color + '"></div>'
            + '<div class="nf-topic-body">'
            +   '<div class="nf-topic-top">'
            +     '<div>'
            +       '<p class="nf-topic-name">'
            +         '<svg style="width:16px;height:16px;flex-shrink:0" viewBox="0 0 24 24" fill="none" stroke="' + color + '" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>'
            +         esc(t.name)
            +       '</p>'
            +       '<p class="nf-topic-desc">' + esc(t.description || 'No description') + '</p>'
            +     '</div>'
            +     '<div class="nf-topic-actions" onclick="event.stopPropagation()">'
            +       '<button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="openPublishModal(' + t.id + ',\'' + esc(t.name).replace(/'/g, "\\'") + '\')">Publish</button>'
            +       '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteTopic(' + t.id + ',\'' + esc(t.name).replace(/'/g, "\\'") + '\')">Delete</button>'
            +     '</div>'
            +   '</div>'
            +   '<div class="nf-topic-meta">'
            +     '<span class="nf-topic-badge nf-badge-subs">' + (t.sub_count || 0) + ' subscriber' + ((t.sub_count || 0) != 1 ? 's' : '') + '</span>'
            +     '<span class="nf-topic-badge nf-badge-msgs">' + (t.msg_count || 0) + ' message' + ((t.msg_count || 0) != 1 ? 's' : '') + '</span>'
            +   '</div>'
            + '</div>'
            + '</div>';
    });
    html += '</div>';
    document.getElementById('nf-topic-cards').innerHTML = html;
}

function filterTopics() {
    var q = (document.getElementById('nf-filter').value || '').toLowerCase();
    if (!q) { renderTopics(allTopics); return; }
    var filtered = allTopics.filter(function(t) {
        return (t.name || '').toLowerCase().indexOf(q) !== -1
            || (t.description || '').toLowerCase().indexOf(q) !== -1;
    });
    renderTopics(filtered);
}

/* ── Topic Detail (expand) ── */
function toggleTopicDetail(id) {
    if (expandedTopicId === id) {
        document.getElementById('nf-detail').style.display = 'none';
        expandedTopicId = null;
        return;
    }
    expandedTopicId = id;
    var detail = document.getElementById('nf-detail');
    detail.style.display = 'block';
    detail.innerHTML = '<p class="ec2-loading">Loading subscriptions...</p>';

    nfApi('list-subs', {topic_id: id}).then(function(d) {
        if (!d || !d.subscriptions) {
            detail.innerHTML = '<p class="ec2-empty">Failed to load subscriptions.</p>';
            return;
        }
        var topic = allTopics.find(function(t) { return t.id == id; });
        renderTopicDetail(topic, d.subscriptions);
    }).catch(function() {
        detail.innerHTML = '<p class="ec2-empty">Error loading subscriptions.</p>';
    });
}

function renderTopicDetail(topic, subs) {
    var html = '<div class="nf-detail-panel">';

    html += '<div class="nf-detail-header">'
        + '<h3 style="display:flex;align-items:center;gap:.5rem">'
        + '<svg style="width:18px;height:18px" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>'
        + esc(topic.name)
        + ' <span style="font-weight:400;font-size:.82rem;color:var(--text-light)">(' + subs.length + ' subscriber' + (subs.length !== 1 ? 's' : '') + ')</span>'
        + '</h3>'
        + '<div style="display:flex;gap:.4rem">'
        + '<button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="openSubscribeModal(' + topic.id + ')">Add Subscriber</button>'
        + '<button class="ec2-btn ec2-btn-sm" onclick="openPublishModal(' + topic.id + ',\'' + esc(topic.name).replace(/'/g, "\\'") + '\')">Publish</button>'
        + '<button class="ec2-btn ec2-btn-sm" onclick="toggleTopicDetail(' + topic.id + ')">Close</button>'
        + '</div></div>';

    html += '<div class="nf-detail-body">';
    if (subs.length) {
        html += '<table class="ec2-grid"><tr><th>Protocol</th><th>Endpoint</th><th>Confirmed</th><th>Added</th><th></th></tr>';
        subs.forEach(function(s) {
            var protoClass = 'nf-proto-' + (s.protocol || 'email');
            var protoIcon = s.protocol === 'webhook'
                ? '<svg style="width:12px;height:12px;vertical-align:middle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>'
                : '<svg style="width:12px;height:12px;vertical-align:middle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>';

            html += '<tr>'
                + '<td><span class="nf-proto-badge ' + protoClass + '">' + protoIcon + ' ' + esc(s.protocol) + '</span></td>'
                + '<td class="ec2-mono" style="font-size:.78rem">' + esc(s.endpoint) + '</td>'
                + '<td>' + (s.confirmed == 1 ? '<span class="ec2-state ec2-state-running">Yes</span>' : '<span class="ec2-state ec2-state-stopped">No</span>') + '</td>'
                + '<td style="font-size:.78rem;color:var(--text-light)">' + esc(formatDate(s.created_at)) + '</td>'
                + '<td><button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="unsubscribe(' + topic.id + ',' + s.id + ')">Remove</button></td>'
                + '</tr>';
        });
        html += '</table>';
    } else {
        html += '<p class="ec2-empty" style="padding:1.5rem">No subscribers. Click <strong>Add Subscriber</strong> to connect endpoints.</p>';
    }
    html += '</div></div>';

    document.getElementById('nf-detail').innerHTML = html;
}

/* ── History ── */
function loadHistory() {
    var tbody = document.getElementById('nf-history-tbody');
    tbody.innerHTML = '<tr><td colspan="5" class="ec2-loading">Loading history...</td></tr>';

    nfApi('history').then(function(d) {
        if (!d || !d.messages || !d.messages.length) {
            tbody.innerHTML = '<tr><td colspan="5" class="ec2-empty">No notifications published yet.</td></tr>';
            var delivered = 0;
            document.getElementById('nf-delivered').textContent = '0';
            return;
        }

        var totalDelivered = 0;
        var html = '';
        d.messages.forEach(function(m) {
            totalDelivered += parseInt(m.delivered || 0);
            html += '<tr>'
                + '<td><strong>' + esc(m.topic_name || 'Topic #' + m.topic_id) + '</strong></td>'
                + '<td>' + esc(m.subject || '(no subject)') + '</td>'
                + '<td><span class="ec2-success">' + (m.delivered || 0) + '</span></td>'
                + '<td><span class="' + (parseInt(m.failed || 0) > 0 ? 'ec2-danger' : '') + '">' + (m.failed || 0) + '</span></td>'
                + '<td style="font-size:.78rem;color:var(--text-light)">' + esc(formatDate(m.published_at)) + '</td>'
                + '</tr>';
        });
        tbody.innerHTML = html;
        document.getElementById('nf-delivered').textContent = totalDelivered;
    }).catch(function() {
        tbody.innerHTML = '<tr><td colspan="5" class="ec2-empty">Error loading history.</td></tr>';
    });
}

/* ── Create Topic Modal ── */
function openCreateTopicModal() {
    document.getElementById('ct-name').value = '';
    document.getElementById('ct-desc').value = '';
    document.getElementById('ct-msg').textContent = '';
    document.getElementById('modal-create-topic').style.display = 'flex';
}

function closeCreateTopicModal() {
    document.getElementById('modal-create-topic').style.display = 'none';
}

function createTopic() {
    var name = document.getElementById('ct-name').value.trim();
    var desc = document.getElementById('ct-desc').value.trim();
    var msgEl = document.getElementById('ct-msg');

    if (!name) { msgEl.textContent = 'Name is required.'; msgEl.style.color = 'var(--red)'; return; }

    nfPost('create-topic', {name: name, description: desc}).then(function(r) {
        if (r && r.ok) {
            closeCreateTopicModal();
            loadTopics();
        } else {
            msgEl.textContent = (r && r.error) || 'Create failed.';
            msgEl.style.color = 'var(--red)';
        }
    }).catch(function() {
        msgEl.textContent = 'Network error.';
        msgEl.style.color = 'var(--red)';
    });
}

function deleteTopic(id, name) {
    if (!confirm('Delete topic "' + name + '"? All subscribers and history will be removed.')) return;
    nfPost('delete-topic', {id: id}).then(function(r) {
        if (r && r.ok) {
            if (expandedTopicId === id) {
                document.getElementById('nf-detail').style.display = 'none';
                expandedTopicId = null;
            }
            loadTopics();
        } else {
            alert((r && r.error) || 'Delete failed.');
        }
    });
}

/* ── Subscribe Modal ── */
function openSubscribeModal(topicId) {
    document.getElementById('sub-topic-id').value = topicId;
    document.getElementById('sub-protocol').value = 'email';
    document.getElementById('sub-endpoint').value = '';
    document.getElementById('sub-msg').textContent = '';
    document.getElementById('modal-subscribe').style.display = 'flex';
}

function closeSubscribeModal() {
    document.getElementById('modal-subscribe').style.display = 'none';
}

function subscribe() {
    var topicId  = document.getElementById('sub-topic-id').value;
    var protocol = document.getElementById('sub-protocol').value;
    var endpoint = document.getElementById('sub-endpoint').value.trim();
    var msgEl    = document.getElementById('sub-msg');

    if (!endpoint) { msgEl.textContent = 'Endpoint is required.'; msgEl.style.color = 'var(--red)'; return; }

    nfPost('subscribe', {topic_id: topicId, protocol: protocol, endpoint: endpoint}).then(function(r) {
        if (r && r.ok) {
            closeSubscribeModal();
            /* Refresh the detail panel */
            var tid = expandedTopicId;
            expandedTopicId = null;
            loadTopics();
            setTimeout(function() { toggleTopicDetail(parseInt(tid)); }, 300);
        } else {
            msgEl.textContent = (r && r.error) || 'Subscribe failed.';
            msgEl.style.color = 'var(--red)';
        }
    }).catch(function() {
        msgEl.textContent = 'Network error.';
        msgEl.style.color = 'var(--red)';
    });
}

function unsubscribe(topicId, subId) {
    if (!confirm('Remove this subscriber?')) return;
    nfPost('unsubscribe', {id: subId}).then(function(r) {
        if (r && r.ok) {
            var tid = expandedTopicId;
            expandedTopicId = null;
            loadTopics();
            setTimeout(function() { toggleTopicDetail(tid); }, 300);
        } else {
            alert((r && r.error) || 'Unsubscribe failed.');
        }
    });
}

/* ── Publish Modal ── */
function openPublishModal(topicId, topicName) {
    document.getElementById('pub-topic-id').value = topicId;
    document.getElementById('publish-title').textContent = 'Publish to ' + topicName;
    document.getElementById('pub-subject').value = '';
    document.getElementById('pub-message').value = '';
    document.getElementById('pub-msg').textContent = '';
    document.getElementById('modal-publish').style.display = 'flex';
}

function closePublishModal() {
    document.getElementById('modal-publish').style.display = 'none';
}

function publishMessage() {
    var topicId = document.getElementById('pub-topic-id').value;
    var subject = document.getElementById('pub-subject').value.trim();
    var message = document.getElementById('pub-message').value.trim();
    var msgEl   = document.getElementById('pub-msg');

    if (!message) { msgEl.textContent = 'Message is required.'; msgEl.style.color = 'var(--red)'; return; }

    nfPost('publish', {topic_id: topicId, subject: subject, message: message}).then(function(r) {
        if (r && r.ok) {
            msgEl.textContent = 'Delivered: ' + r.delivered + ' / Failed: ' + r.failed + ' / Total: ' + r.total;
            msgEl.style.color = r.failed > 0 ? 'var(--red)' : '#16a34a';
            loadHistory();
            /* Refresh topic counts */
            loadTopics();
        } else {
            msgEl.textContent = (r && r.error) || 'Publish failed.';
            msgEl.style.color = 'var(--red)';
        }
    }).catch(function() {
        msgEl.textContent = 'Network error.';
        msgEl.style.color = 'var(--red)';
    });
}
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>loadTopics();</script>

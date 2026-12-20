<?php
$page_id = 'vms'; $page_title = 'Virtual Machines';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>

<!-- ===== MAIN CONTENT ===== -->
<main class="ec2-main">

<!-- ==================== INSTANCES VIEW ==================== -->
<div class="ec2-view active" id="view-instances">
    <div class="ec2-topbar">
        <h1 class="ec2-title"><svg class="si-title" viewBox="0 0 28 28"><rect x="2" y="4" width="24" height="8" rx="2.5" fill="url(#gTSrv)"/><rect x="5.5" y="6.5" width="3" height="3" rx="1" fill="#fff" opacity=".85"/><rect x="10" y="7" width="4" height="2" rx=".8" fill="#fff" opacity=".5"/><circle cx="21.5" cy="8" r="2" fill="#4ade80"/><rect x="2" y="15" width="24" height="8" rx="2.5" fill="url(#gTSrv)" opacity=".7"/><rect x="5.5" y="17.5" width="3" height="3" rx="1" fill="#fff" opacity=".85"/><rect x="10" y="18" width="4" height="2" rx=".8" fill="#fff" opacity=".5"/><circle cx="21.5" cy="19" r="2" fill="#4ade80" opacity=".7"/><defs><linearGradient id="gTSrv" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#f97316"/><stop offset="1" stop-color="#c2410c"/></linearGradient></defs></svg>Instances <span class="ec2-count" id="inst-count">(0)</span></h1>
        <div class="ec2-topbar-info">
            <a href="#" class="ec2-info-link">Info</a>
        </div>
    </div>

    <!-- Action Bar -->
    <div class="ec2-action-bar">
        <div class="ec2-action-left">
            <button class="ec2-btn" id="btn-connect" disabled onclick="connectToVm()"><svg class="si-btn" viewBox="0 0 20 20"><path d="M3 4a2 2 0 012-2h10a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V4z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M7 18h6M10 14v4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>Connect</button>
            <div class="ec2-dropdown">
                <button class="ec2-btn" id="btn-instance-state" disabled>Instance state <span class="ec2-caret">&#9662;</span></button>
                <div class="ec2-dropdown-menu" id="menu-state">
                    <a href="#" data-action="start"><svg class="si-menu" viewBox="0 0 16 16"><polygon points="4,2 14,8 4,14" fill="#16a34a"/></svg>Start instance</a>
                    <a href="#" data-action="stop"><svg class="si-menu" viewBox="0 0 16 16"><rect x="3" y="3" width="10" height="10" rx="1.5" fill="#9ca3af"/></svg>Stop instance</a>
                    <a href="#" data-action="reboot"><svg class="si-menu" viewBox="0 0 16 16"><path d="M13 8A5 5 0 113 8" fill="none" stroke="#3b82f6" stroke-width="1.8"/><path d="M13 3v5h-5" fill="none" stroke="#3b82f6" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>Reboot instance</a>
                    <a href="#" data-action="suspend"><svg class="si-menu" viewBox="0 0 16 16"><rect x="3" y="3" width="3.5" height="10" rx="1" fill="#d97706"/><rect x="9.5" y="3" width="3.5" height="10" rx="1" fill="#d97706"/></svg>Suspend instance</a>
                    <a href="#" data-action="resume"><svg class="si-menu" viewBox="0 0 16 16"><polygon points="3,2 13,8 3,14" fill="#2dd4bf"/></svg>Resume instance</a>
                    <div class="ec2-dropdown-divider"></div>
                    <a href="#" data-action="destroy" class="ec2-danger"><svg class="si-menu" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#dc2626" stroke-width="1.5"/><line x1="5" y1="5" x2="11" y2="11" stroke="#dc2626" stroke-width="1.5" stroke-linecap="round"/><line x1="11" y1="5" x2="5" y2="11" stroke="#dc2626" stroke-width="1.5" stroke-linecap="round"/></svg>Terminate instance</a>
                </div>
            </div>
            <div class="ec2-dropdown">
                <button class="ec2-btn" id="btn-actions" disabled>Actions <span class="ec2-caret">&#9662;</span></button>
                <div class="ec2-dropdown-menu" id="menu-actions">
                    <div class="ec2-dropdown-label">Instance settings</div>
                    <a href="#" data-action="resize"><svg class="si-menu" viewBox="0 0 16 16"><path d="M2 10V6h4M14 6v4h-4" fill="none" stroke="#6366f1" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M2 6l4 4M14 10l-4-4" fill="none" stroke="#6366f1" stroke-width="1.5" stroke-linecap="round"/></svg>Resize (CPU/RAM)</a>
                    <a href="#" data-action="rename"><svg class="si-menu" viewBox="0 0 16 16"><path d="M11.5 2.5l2 2-8 8H3.5v-2l8-8z" fill="none" stroke="#64748b" stroke-width="1.3" stroke-linejoin="round"/></svg>Rename</a>
                    <div class="ec2-dropdown-divider"></div>
                    <div class="ec2-dropdown-label">Snapshots &amp; backup</div>
                    <a href="#" data-action="snapshot"><svg class="si-menu" viewBox="0 0 16 16"><rect x="2" y="4" width="12" height="9" rx="1.5" fill="none" stroke="#0891b2" stroke-width="1.3"/><circle cx="8" cy="8.5" r="2.5" fill="none" stroke="#0891b2" stroke-width="1.3"/><rect x="9" y="4" width="3" height="2" rx=".5" fill="#0891b2" opacity=".5"/></svg>Take snapshot</a>
                    <a href="#" data-action="snapshots-list"><svg class="si-menu" viewBox="0 0 16 16"><rect x="1" y="2" width="14" height="3" rx="1" fill="#0891b2" opacity=".3"/><rect x="1" y="6.5" width="14" height="3" rx="1" fill="#0891b2" opacity=".55"/><rect x="1" y="11" width="14" height="3" rx="1" fill="#0891b2" opacity=".85"/></svg>View snapshots</a>
                    <a href="#" data-action="snapshot-export"><svg class="si-menu" viewBox="0 0 16 16"><path d="M8 2v8M5 7l3 3 3-3" fill="none" stroke="#0891b2" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M2 12v2h12v-2" fill="none" stroke="#0891b2" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Export to MC1OS</a>
                    <div class="ec2-dropdown-divider"></div>
                    <div class="ec2-dropdown-label">Images</div>
                    <a href="#" data-action="create-mc1m"><svg class="si-menu" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#7c3aed" stroke-width="1.3"/><circle cx="8" cy="8" r="3" fill="none" stroke="#7c3aed" stroke-width="1"/><circle cx="8" cy="8" r="1" fill="#7c3aed"/></svg>Create MC1M image</a>
                    <div class="ec2-dropdown-divider"></div>
                    <div class="ec2-dropdown-label">Networking</div>
                    <a href="#" data-action="vnc-console"><svg class="si-menu" viewBox="0 0 16 16"><rect x="2" y="2" width="12" height="9" rx="1.5" fill="none" stroke="#059669" stroke-width="1.3"/><line x1="5" y1="13" x2="11" y2="13" stroke="#059669" stroke-width="1.3" stroke-linecap="round"/><line x1="8" y1="11" x2="8" y2="13" stroke="#059669" stroke-width="1.3"/></svg>VNC console</a>
                    <a href="#" data-action="detail"><svg class="si-menu" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#3b82f6" stroke-width="1.3"/><line x1="8" y1="7" x2="8" y2="12" stroke="#3b82f6" stroke-width="1.5" stroke-linecap="round"/><circle cx="8" cy="5" r=".8" fill="#3b82f6"/></svg>View details</a>
                </div>
            </div>
        </div>
        <div class="ec2-action-right">
            <button class="ec2-btn ec2-btn-primary" onclick="switchView('launch')"><svg class="si-btn" viewBox="0 0 20 20" style="color:#fff"><path d="M10 2l-7 4.5v7L10 18l7-4.5v-7L10 2z" fill="none" stroke="currentColor" stroke-width="1.4"/><path d="M8 7l5 3-5 3V7z" fill="currentColor"/></svg>Launch instances</button>
        </div>
    </div>

    <!-- Filter bar -->
    <div class="ec2-filter-bar">
        <input type="text" id="inst-filter" class="ec2-filter-input" placeholder="Filter by name, host, or state..." oninput="filterInstances()">
        <span id="inst-poll-status" class="ec2-poll-status"></span>
    </div>

    <!-- Instance Grid -->
    <div class="ec2-grid-container">
        <table class="ec2-grid" id="inst-grid">
            <thead>
                <tr>
                    <th class="ec2-check-col"><input type="checkbox" id="inst-check-all" onchange="toggleCheckAll()"></th>
                    <th class="ec2-sortable" data-sort="name">Name</th>
                    <th class="ec2-sortable" data-sort="id">Instance ID</th>
                    <th class="ec2-sortable" data-sort="state">Instance state</th>
                    <th class="ec2-sortable" data-sort="type">Instance type</th>
                    <th>Platform</th>
                    <th class="ec2-sortable" data-sort="host">Hypervisor</th>
                    <th>CPU</th>
                    <th>RAM</th>
                </tr>
            </thead>
            <tbody id="inst-tbody">
                <tr><td colspan="9" class="ec2-loading">Scanning hypervisors...</td></tr>
            </tbody>
        </table>
    </div>

    <!-- Detail shown in modal via openVmDetail() -->
</div>

</main>
</div><!-- /ec2-layout -->

<!-- ===== CONTEXT MENU ===== -->
<div id="ctx-menu" class="ec2-ctx-menu" style="display:none">
    <a href="#" data-action="detail"><svg class="si-menu" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#3b82f6" stroke-width="1.3"/><line x1="8" y1="7" x2="8" y2="12" stroke="#3b82f6" stroke-width="1.5" stroke-linecap="round"/><circle cx="8" cy="5" r=".8" fill="#3b82f6"/></svg>View details</a>
    <a href="#" data-action="vnc-console"><svg class="si-menu" viewBox="0 0 16 16"><rect x="2" y="2" width="12" height="9" rx="1.5" fill="none" stroke="#059669" stroke-width="1.3"/><line x1="5" y1="13" x2="11" y2="13" stroke="#059669" stroke-width="1.3" stroke-linecap="round"/><line x1="8" y1="11" x2="8" y2="13" stroke="#059669" stroke-width="1.3"/></svg>Connect (VNC)</a>
    <div class="ec2-dropdown-divider"></div>
    <a href="#" data-action="start"><svg class="si-menu" viewBox="0 0 16 16"><polygon points="4,2 14,8 4,14" fill="#16a34a"/></svg>Start instance</a>
    <a href="#" data-action="stop"><svg class="si-menu" viewBox="0 0 16 16"><rect x="3" y="3" width="10" height="10" rx="1.5" fill="#9ca3af"/></svg>Stop instance</a>
    <a href="#" data-action="reboot"><svg class="si-menu" viewBox="0 0 16 16"><path d="M13 8A5 5 0 113 8" fill="none" stroke="#3b82f6" stroke-width="1.8"/><path d="M13 3v5h-5" fill="none" stroke="#3b82f6" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>Reboot instance</a>
    <a href="#" data-action="suspend"><svg class="si-menu" viewBox="0 0 16 16"><rect x="3" y="3" width="3.5" height="10" rx="1" fill="#d97706"/><rect x="9.5" y="3" width="3.5" height="10" rx="1" fill="#d97706"/></svg>Suspend instance</a>
    <a href="#" data-action="resume"><svg class="si-menu" viewBox="0 0 16 16"><polygon points="3,2 13,8 3,14" fill="#2dd4bf"/></svg>Resume instance</a>
    <div class="ec2-dropdown-divider"></div>
    <a href="#" data-action="resize"><svg class="si-menu" viewBox="0 0 16 16"><path d="M2 10V6h4M14 6v4h-4" fill="none" stroke="#6366f1" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M2 6l4 4M14 10l-4-4" fill="none" stroke="#6366f1" stroke-width="1.5" stroke-linecap="round"/></svg>Resize (CPU/RAM)</a>
    <a href="#" data-action="snapshot"><svg class="si-menu" viewBox="0 0 16 16"><rect x="2" y="4" width="12" height="9" rx="1.5" fill="none" stroke="#0891b2" stroke-width="1.3"/><circle cx="8" cy="8.5" r="2.5" fill="none" stroke="#0891b2" stroke-width="1.3"/></svg>Take snapshot</a>
    <a href="#" data-action="snapshot-export"><svg class="si-menu" viewBox="0 0 16 16"><path d="M8 2v8M5 7l3 3 3-3" fill="none" stroke="#0891b2" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M2 12v2h12v-2" fill="none" stroke="#0891b2" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Export to MC1OS</a>
    <a href="#" data-action="create-mc1m"><svg class="si-menu" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#7c3aed" stroke-width="1.3"/><circle cx="8" cy="8" r="3" fill="none" stroke="#7c3aed" stroke-width="1"/><circle cx="8" cy="8" r="1" fill="#7c3aed"/></svg>Create MC1M image</a>
    <div class="ec2-dropdown-divider"></div>
    <a href="#" data-action="destroy" class="ec2-danger"><svg class="si-menu" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#dc2626" stroke-width="1.5"/><line x1="5" y1="5" x2="11" y2="11" stroke="#dc2626" stroke-width="1.5" stroke-linecap="round"/><line x1="11" y1="5" x2="5" y2="11" stroke="#dc2626" stroke-width="1.5" stroke-linecap="round"/></svg>Terminate instance</a>
</div>

<!-- ===== MODALS ===== -->
<div id="vm-modal" class="ss-modal" style="display:none"><div class="ss-modal-content" style="max-width:900px"><div class="ss-modal-header"><h2 id="vm-modal-title">Details</h2><button class="ss-modal-close" onclick="closeModal('vm-modal')">&times;</button></div><div id="vm-modal-body"></div></div></div>
<div id="snap-modal" class="ss-modal" style="display:none"><div class="ss-modal-content" style="max-width:700px"><div class="ss-modal-header"><h2>Take Snapshot</h2><button class="ss-modal-close" onclick="closeModal('snap-modal')">&times;</button></div><div id="snap-modal-body"></div></div></div>
<div id="tpl-modal" class="ss-modal" style="display:none"><div class="ss-modal-content" style="max-width:500px"><div class="ss-modal-header"><h2>Create MC1M Image</h2><button class="ss-modal-close" onclick="closeModal('tpl-modal')">&times;</button></div><div id="tpl-modal-body"></div></div></div>
<div id="fs-modal" class="ss-modal" style="display:none"><div class="ss-modal-content" style="max-width:600px"><div class="ss-modal-header"><h2>Browse Filesystem</h2><button class="ss-modal-close" onclick="closeModal('fs-modal')">&times;</button></div><div id="fs-modal-body"></div></div></div>

<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<script src="/app/js/vms-icons.js?v=<?= SS_APP_VERSION ?>"></script>
<script src="/app/js/vms-core.js?v=<?= SS_APP_VERSION ?>"></script>
<script>
var allVms = [], selectedVm = null, pollTimer = null;

// Uses vmApi/vmPost/openModal/closeModal/esc from vms-core.js

// Sidebar links are now <a href="page.php"> — no JS switching needed

// ── SVG Icon Library ──
var IC = {
    running: '<svg class="si-state" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="#dcfce7"/><circle cx="8" cy="8" r="4" fill="#4ade80"/><circle cx="8" cy="8" r="2" fill="#16a34a"/><circle cx="6.5" cy="6" r="1" fill="#fff" opacity=".5"/></svg>',
    stopped: '<svg class="si-state" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="#f3f4f6"/><rect x="5" y="5" width="6" height="6" rx="1" fill="#9ca3af"/><rect x="6" y="6" width="4" height="4" rx=".5" fill="#d1d5db"/></svg>',
    paused:  '<svg class="si-state" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="#fef9c3"/><rect x="5" y="4.5" width="2.5" height="7" rx=".8" fill="#d97706"/><rect x="8.5" y="4.5" width="2.5" height="7" rx=".8" fill="#d97706"/></svg>',
    pending: '<svg class="si-state" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="#fef3c7"/><circle cx="8" cy="8" r="3.5" fill="none" stroke="#f59e0b" stroke-width="1.5" stroke-dasharray="4 2"><animateTransform attributeName="transform" type="rotate" from="0 8 8" to="360 8 8" dur="2s" repeatCount="indefinite"/></circle></svg>',
    kvm:     '<svg class="si-plat" viewBox="0 0 20 20"><rect x="1" y="3" width="18" height="14" rx="3" fill="url(#gKvm)"/><rect x="4" y="6" width="5" height="2" rx=".8" fill="#fff" opacity=".9"/><rect x="4" y="9.5" width="3" height="1.5" rx=".5" fill="#fff" opacity=".5"/><circle cx="15" cy="10" r="2" fill="#4ade80" opacity=".9"/><text x="10" y="17.5" text-anchor="middle" fill="#fff" font-size="3.5" font-weight="700" opacity=".7">KVM</text><defs><linearGradient id="gKvm" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#3b82f6"/><stop offset="1" stop-color="#1d4ed8"/></linearGradient></defs></svg>',
    hyperv:  '<svg class="si-plat" viewBox="0 0 20 20"><rect x="1" y="3" width="18" height="14" rx="3" fill="url(#gHv)"/><rect x="4" y="6" width="5" height="2" rx=".8" fill="#fff" opacity=".9"/><rect x="4" y="9.5" width="3" height="1.5" rx=".5" fill="#fff" opacity=".5"/><circle cx="15" cy="10" r="2" fill="#4ade80" opacity=".9"/><text x="10" y="17.5" text-anchor="middle" fill="#fff" font-size="2.8" font-weight="700" opacity=".7">HV</text><defs><linearGradient id="gHv" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#f59e0b"/><stop offset="1" stop-color="#b45309"/></linearGradient></defs></svg>',
    server:  '<svg class="si-detail" viewBox="0 0 24 24"><rect x="2" y="3" width="20" height="7" rx="2" fill="url(#gDet)"/><rect x="5" y="5.5" width="3" height="2" rx=".8" fill="#fff" opacity=".8"/><circle cx="18" cy="6.5" r="1.5" fill="#4ade80"/><rect x="2" y="13" width="20" height="7" rx="2" fill="url(#gDet)" opacity=".7"/><rect x="5" y="15.5" width="3" height="2" rx=".8" fill="#fff" opacity=".8"/><circle cx="18" cy="16.5" r="1.5" fill="#4ade80" opacity=".7"/><defs><linearGradient id="gDet" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#475569"/><stop offset="1" stop-color="#1e293b"/></linearGradient></defs></svg>',
    cpu:     '<svg class="si-detail" viewBox="0 0 24 24"><rect x="6" y="6" width="12" height="12" rx="2" fill="url(#gCpu)"/><rect x="9" y="9" width="6" height="6" rx="1" fill="#fff" opacity=".3"/><line x1="9" y1="4" x2="9" y2="6" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><line x1="12" y1="4" x2="12" y2="6" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><line x1="15" y1="4" x2="15" y2="6" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><line x1="9" y1="18" x2="9" y2="20" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><line x1="12" y1="18" x2="12" y2="20" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><line x1="15" y1="18" x2="15" y2="20" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><line x1="4" y1="9" x2="6" y2="9" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><line x1="4" y1="12" x2="6" y2="12" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><line x1="4" y1="15" x2="6" y2="15" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><line x1="18" y1="9" x2="20" y2="9" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><line x1="18" y1="12" x2="20" y2="12" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><line x1="18" y1="15" x2="20" y2="15" stroke="#64748b" stroke-width="1.5" stroke-linecap="round"/><defs><linearGradient id="gCpu" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#6366f1"/><stop offset="1" stop-color="#4338ca"/></linearGradient></defs></svg>',
    ram:     '<svg class="si-detail" viewBox="0 0 24 24"><rect x="2" y="7" width="20" height="10" rx="2" fill="url(#gRam)"/><rect x="4.5" y="4" width="2.5" height="5" rx=".8" fill="#10b981" opacity=".8"/><rect x="8" y="4" width="2.5" height="5" rx=".8" fill="#10b981" opacity=".65"/><rect x="11.5" y="4" width="2.5" height="5" rx=".8" fill="#10b981" opacity=".5"/><rect x="15" y="4" width="2.5" height="5" rx=".8" fill="#10b981" opacity=".35"/><rect x="18.5" y="9" width="1.5" height="3" rx=".5" fill="#fff" opacity=".4"/><defs><linearGradient id="gRam" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#059669"/><stop offset="1" stop-color="#065f46"/></linearGradient></defs></svg>',
    id:      '<svg class="si-detail" viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="3" fill="url(#gId)"/><rect x="5" y="8" width="6" height="4" rx="1" fill="#fff" opacity=".25"/><line x1="13" y1="9" x2="19" y2="9" stroke="#fff" stroke-width="1" opacity=".6" stroke-linecap="round"/><line x1="13" y1="12" x2="17" y2="12" stroke="#fff" stroke-width="1" opacity=".4" stroke-linecap="round"/><line x1="5" y1="15" x2="19" y2="15" stroke="#fff" stroke-width="1" opacity=".3" stroke-linecap="round"/><defs><linearGradient id="gId" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#0ea5e9"/><stop offset="1" stop-color="#0369a1"/></linearGradient></defs></svg>'
};

// ── State helpers ──
function stateClass(s) { s=(s||'').toLowerCase().replace(/\s/g,''); return s==='running'?'ec2-state-running':(s==='shutoff'||s==='off'?'ec2-state-stopped':'ec2-state-pending'); }
function stateIcon(s) { s=(s||'').toLowerCase().replace(/\s/g,''); if(s==='running') return IC.running; if(s==='shutoff'||s==='off') return IC.stopped; if(s==='paused'||s==='saved') return IC.paused; return IC.pending; }
function stateLabel(s) { s=(s||'').toLowerCase().replace(/\s/g,''); if(s==='running') return 'Running'; if(s==='shutoff'||s==='off') return 'Stopped'; if(s==='paused') return 'Paused'; if(s==='saved') return 'Saved'; return s; }
function genId(v) { return 'mc1-' + (v.name||'').replace(/[^a-z0-9]/gi,'').slice(0,8).toLowerCase() + Math.abs(hashStr(v.name+v.host)).toString(16).slice(0,6); }
function hashStr(s) { var h=0; for(var i=0;i<s.length;i++){h=((h<<5)-h)+s.charCodeAt(i); h|=0;} return h; }
function platformIcon(t) { return t==='hyperv'?IC.hyperv:IC.kvm; }
function platformLabel(t) { return (t||'').toUpperCase(); }

// ── Instances Grid ──
function loadInstances() {
    vmApi('vms').then(function(d) {
        if(!d||!d.vms) { console.error('loadInstances failed:', JSON.stringify(d)); return; }
        allVms = d.vms;
        document.getElementById('inst-count').textContent = '('+d.total+')';
        document.getElementById('inst-poll-status').textContent = 'Last scan: '+new Date().toLocaleTimeString();
        renderGrid(allVms);
    });
}

function renderGrid(vms) {
    var tbody = document.getElementById('inst-tbody');
    if(!vms.length) { tbody.innerHTML='<tr><td colspan="9" class="ec2-empty">No instances found.<br><button class="ec2-btn ec2-btn-primary" style="margin-top:.5rem" onclick="switchView(\'launch\')">Launch instance</button></td></tr>'; return; }
    var html = '';
    vms.forEach(function(v,i) {
        var id = genId(v);
        var sc = stateClass(v.state);
        var checked = selectedVm && selectedVm.name===v.name && selectedVm.host===v.host ? ' checked' : '';
        html += '<tr class="ec2-row' + (checked?' ec2-row-selected':'') + '" data-idx="'+i+'" oncontextmenu="onCtxMenu(event,'+i+')" onclick="selectRow('+i+')">'
            + '<td class="ec2-check-col"><input type="checkbox" class="inst-check" data-idx="'+i+'"'+checked+' onclick="event.stopPropagation();selectRow('+i+')"></td>'
            + '<td><strong>'+esc(v.name)+'</strong></td>'
            + '<td class="ec2-mono">'+id+'</td>'
            + '<td><span class="ec2-state '+sc+'">'+stateIcon(v.state)+' <span>'+stateLabel(v.state)+'</span></span></td>'
            + '<td class="ec2-mono">'+(v.mem_gb?'mc1.'+v.cpu+'x'+v.mem_gb+'g':'custom')+'</td>'
            + '<td>'+platformIcon(v.type)+'</td>'
            + '<td>'+esc(v.host)+'</td>'
            + '<td>'+(v.cpu||'-')+'</td>'
            + '<td>'+(v.mem_gb?v.mem_gb+'G':'-')+'</td>'
            + '</tr>';
    });
    tbody.innerHTML = html;
}

function filterInstances() {
    var q = document.getElementById('inst-filter').value.toLowerCase();
    if(!q) { renderGrid(allVms); return; }
    renderGrid(allVms.filter(function(v){ return (v.name+v.host+v.state+v.type).toLowerCase().indexOf(q)>=0; }));
}

// ── Row selection ──
function selectRow(idx) {
    selectedVm = allVms[idx];
    document.querySelectorAll('.ec2-row').forEach(function(r){r.classList.remove('ec2-row-selected');});
    document.querySelectorAll('.inst-check').forEach(function(c){c.checked=false;});
    var row = document.querySelector('.ec2-row[data-idx="'+idx+'"]');
    if(row) { row.classList.add('ec2-row-selected'); var cb=row.querySelector('.inst-check'); if(cb) cb.checked=true; }
    // Enable action buttons
    document.getElementById('btn-connect').disabled=false;
    document.getElementById('btn-instance-state').disabled=false;
    document.getElementById('btn-actions').disabled=false;
    // Detail shown via modal on double-click or Actions → View details
}

function toggleCheckAll() {
    var checked = document.getElementById('inst-check-all').checked;
    document.querySelectorAll('.inst-check').forEach(function(c){c.checked=checked;});
}

// ── Detail Panel ──
function toggleDetailPanel() {
    var body = document.getElementById('detail-body');
    var toggle = document.getElementById('detail-toggle');
    if(body.style.display==='none') { body.style.display='block'; toggle.innerHTML='&#9650;'; }
    else { body.style.display='none'; toggle.innerHTML='&#9660;'; }
}

function loadDetailPanel(v) {
    document.getElementById('detail-title').textContent = v.name;
    document.getElementById('detail-body').style.display = 'block';
    document.getElementById('detail-toggle').innerHTML = '&#9650;';
    var html = '<div class="ec2-detail-grid">'
        + '<div class="ec2-detail-card">'+IC.id+'<span class="ec2-detail-label">Instance ID</span><span class="ec2-mono" style="font-size:.82rem">'+genId(v)+'</span></div>'
        + '<div class="ec2-detail-card">'+stateIcon(v.state)+'<span class="ec2-detail-label">State</span><span class="ec2-state '+stateClass(v.state)+'" style="font-weight:600">'+stateLabel(v.state)+'</span></div>'
        + '<div class="ec2-detail-card">'+platformIcon(v.type)+'<span class="ec2-detail-label">Platform</span><span>'+platformLabel(v.type)+'</span></div>'
        + '<div class="ec2-detail-card">'+IC.server+'<span class="ec2-detail-label">Hypervisor</span><span>'+esc(v.host)+'</span></div>'
        + '<div class="ec2-detail-card">'+IC.cpu+'<span class="ec2-detail-label">vCPU</span><span style="font-size:1.1rem;font-weight:700">'+(v.cpu||'-')+'</span></div>'
        + '<div class="ec2-detail-card">'+IC.ram+'<span class="ec2-detail-label">Memory</span><span style="font-size:1.1rem;font-weight:700">'+(v.mem_gb?v.mem_gb+' GB':'-')+'</span></div>'
        + '</div>'
        + '<div style="margin-top:.75rem"><button class="ec2-btn ec2-btn-sm" onclick="openVmDetail(\''+esc(v.host)+'\',\''+esc(v.name)+'\',\''+esc(v.type)+'\')"><svg class="si-btn" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="currentColor" stroke-width="1.2"/><line x1="8" y1="7" x2="8" y2="12" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/><circle cx="8" cy="5" r=".7" fill="currentColor"/></svg>Full details</button></div>';
    document.getElementById('detail-content').innerHTML = html;
}

// ── Context Menu ──
function onCtxMenu(e, idx) {
    e.preventDefault();
    selectRow(idx);
    var menu = document.getElementById('ctx-menu');
    menu.style.display = 'block';
    menu.style.left = e.pageX + 'px';
    menu.style.top = e.pageY + 'px';
}
document.addEventListener('click', function(){ document.getElementById('ctx-menu').style.display='none'; });

// ── Dropdown Menus ──
document.querySelectorAll('.ec2-dropdown').forEach(function(dd){
    dd.querySelector('.ec2-btn').addEventListener('click',function(e){
        e.stopPropagation();
        var menu = dd.querySelector('.ec2-dropdown-menu');
        document.querySelectorAll('.ec2-dropdown-menu').forEach(function(m){if(m!==menu) m.classList.remove('show');});
        menu.classList.toggle('show');
    });
});
document.addEventListener('click',function(){ document.querySelectorAll('.ec2-dropdown-menu').forEach(function(m){m.classList.remove('show');}); });

// ── Action Dispatch (unified for dropdowns + context menu) ──
document.addEventListener('click', function(e) {
    var a = e.target.closest('[data-action]');
    if(!a || !selectedVm) return;
    e.preventDefault();
    document.getElementById('ctx-menu').style.display='none';
    document.querySelectorAll('.ec2-dropdown-menu').forEach(function(m){m.classList.remove('show');});
    var action = a.dataset.action;
    var v = selectedVm;
    switch(action) {
        case 'start': case 'stop': case 'reboot': case 'suspend': case 'resume': case 'destroy':
            vmDo(action, v); break;
        case 'detail':
            openVmDetail(v.host, v.name, v.type); break;
        case 'resize':
            resizeVm(v); break;
        case 'snapshot':
            openSnapshotModal(v); break;
        case 'snapshot-export':
            openSnapshotModal(v, 's3'); break;
        case 'snapshots-list':
            openVmDetail(v.host, v.name, v.type); break;
        case 'create-mc1m':
            openMc1mModal(v); break;
        case 'vnc-console':
            connectToVm(); break;
    }
});

// ── VM Actions ──
function vmDo(action, v) {
    var map = { kvm:{start:'kvm-start',stop:'kvm-shutdown',reboot:'kvm-reboot',suspend:'kvm-suspend',resume:'kvm-resume',destroy:'kvm-destroy'}, hyperv:{start:'hv-start',stop:'hv-stop',reboot:'hv-restart',suspend:'hv-suspend',resume:'hv-resume',destroy:'hv-stop'} };
    var apiAction = (map[v.type]||map.kvm)[action];
    if(action==='destroy' && !confirm('Terminate "'+v.name+'"? This cannot be undone.')) return;
    if(action==='stop' && !confirm('Stop "'+v.name+'"?')) return;
    vmPost(apiAction, {host:v.host, name:v.name}).then(function(d){
        ssToast(d.output||d.error||'Done', d.error?'error':'success');
        setTimeout(loadInstances, 1500);
    });
}

function resizeVm(v) {
    var cpu = prompt('New vCPU count:', v.cpu||4); if(!cpu) return;
    var mem = prompt(v.type==='kvm'?'New RAM (MB):':'New RAM (GB):', v.type==='kvm'?(v.mem_gb?v.mem_gb*1024:8192):(v.mem_gb||8)); if(!mem) return;
    var action = v.type==='kvm'?'kvm-resize':'hv-resize';
    var body = {host:v.host, name:v.name, cpu:cpu};
    body[v.type==='kvm'?'mem_mb':'mem_gb'] = mem;
    vmPost(action, body).then(function(d){ ssToast(d.output||d.error||'Resized (restart required)', d.error?'error':'success'); });
}

function connectToVm() {
    if(!selectedVm) return;
    window.open('terminal.php', '_blank');
}

// ── VM Detail Modal ──
function openVmDetail(host, name, type) {
    openModal('vm-modal');
    document.getElementById('vm-modal-title').textContent = name;
    document.getElementById('vm-modal-body').innerHTML = '<p class="ec2-loading">Loading...</p>';
    vmApi('vm-detail',{host:host,name:name}).then(function(d){
        var html = '<div class="ec2-detail-grid" style="margin-bottom:1rem">'
            + '<div><span class="ec2-detail-label">Host</span>'+esc(d.host)+'</div>'
            + '<div><span class="ec2-detail-label">Platform</span><span class="ec2-platform-badge ec2-platform-'+d.type+'">'+platformLabel(d.type)+'</span></div>'
            + '</div>';
        if(d.type==='kvm') {
            html += '<div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem">';
            html += '<div><h3 style="margin-bottom:.4rem;font-size:.9rem">Domain Info</h3><pre class="ec2-pre">'+esc(d.info||'')+'</pre></div>';
            html += '<div><h3 style="margin-bottom:.4rem;font-size:.9rem">Network</h3><pre class="ec2-pre">'+esc(d.interfaces||'')+'</pre></div>';
            html += '</div><h3 style="margin:.75rem 0 .4rem;font-size:.9rem">Disks</h3><pre class="ec2-pre">'+esc(d.disks||'')+'</pre>';
        } else {
            html += '<h3 style="margin-bottom:.4rem;font-size:.9rem">Configuration</h3><pre class="ec2-pre" style="max-height:350px;overflow-y:auto">'+esc(d.info||'')+'</pre>';
        }
        html += '<div style="margin-top:1rem;display:flex;gap:.5rem;flex-wrap:wrap">'
            + '<button class="ec2-btn ec2-btn-sm" onclick="loadSnapsInModal(\''+esc(host)+'\',\''+esc(name)+'\',\''+esc(type)+'\')">Snapshots</button>'
            + '<button class="ec2-btn ec2-btn-sm" onclick="closeModal(\'vm-modal\');openSnapshotModal({host:\''+esc(host)+'\',name:\''+esc(name)+'\',type:\''+esc(type)+'\'})">Take Snapshot</button>'
            + '<button class="ec2-btn ec2-btn-sm" onclick="closeModal(\'vm-modal\');openMc1mModal({host:\''+esc(host)+'\',name:\''+esc(name)+'\'})">Create MC1M</button>'
            + '</div><div id="modal-snaps" style="margin-top:1rem"></div>';
        document.getElementById('vm-modal-body').innerHTML = html;
    });
}

function loadSnapsInModal(host, name, type) {
    var el = document.getElementById('modal-snaps');
    el.innerHTML = '<p>Loading...</p>';
    var action = type==='kvm'?'kvm-snapshots':'hv-checkpoints';
    vmApi(action,{host:host,name:name}).then(function(d){
        var s = d.snapshots||d.checkpoints||[]; if(!Array.isArray(s)) s=[s];
        if(!s.length){el.innerHTML='<p class="ec2-muted">No snapshots</p>';return;}
        var h='<table class="ec2-grid"><tr><th>Name</th><th>Created</th><th>Actions</th></tr>';
        s.forEach(function(snap){
            var sn=snap.name||snap.Name||'', sc=snap.created||snap.CreationTime||'';
            h+='<tr><td>'+esc(sn)+'</td><td>'+esc(sc)+'</td><td>';
            if(type==='kvm') h+='<button class="ec2-btn ec2-btn-sm" onclick="revertSnap(\''+esc(host)+'\',\''+esc(name)+'\',\''+esc(sn)+'\')">Revert</button> <button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteSnap(\''+esc(host)+'\',\''+esc(name)+'\',\''+esc(sn)+'\')">Delete</button>';
            h+='</td></tr>';
        });
        el.innerHTML = h+'</table>';
    });
}
function revertSnap(h,n,s){if(!confirm('Revert "'+n+'" to "'+s+'"?'))return;post('kvm-revert',{host:h,name:n,snapshot_name:s}).then(function(d){ssToast(d.output||d.error||'Reverted',d.error?'error':'success');});}
function deleteSnap(h,n,s){if(!confirm('Delete snapshot "'+s+'"?'))return;post('kvm-delete-snap',{host:h,name:n,snapshot_name:s}).then(function(d){ssToast(d.output||d.error||'Deleted',d.error?'error':'success');});}

// ── Snapshot Modal ──
var snapCtx = {};
function openSnapshotModal(v, presetDest) {
    snapCtx = v;
    openModal('snap-modal');
    document.getElementById('snap-modal-body').innerHTML = '<p class="ec2-loading">Loading destinations...</p>';
    vmApi('snapshot-destinations',{host:v.host}).then(function(d){
        var dests = d.destinations||[];
        var html = '<div class="ec2-form-row"><label>Instance</label><span><strong>'+esc(v.name)+'</strong> on '+esc(v.host)+'</span></div>';
        html += '<div class="ec2-form-row"><label>Snapshot Name</label><input id="snap-name" class="ec2-input" value="snap-'+new Date().toISOString().replace(/[:.]/g,'-').slice(0,19)+'"></div>';
        html += '<div class="ec2-form-row"><label>Destination</label><select id="snap-dest" class="ec2-input" onchange="onSnapDestChange()">';
        dests.forEach(function(dest,i){html+='<option value="'+i+'" data-type="'+dest.type+'" data-path="'+esc(dest.path||dest.bucket||dest.device||'')+'"'+(presetDest==='s3'&&dest.type==='s3'?' selected':'')+'>'+esc(dest.label)+'</option>';});
        html += '</select></div>';
        html += '<div class="ec2-form-row"><label>Save Path</label><div style="display:flex;gap:.5rem"><input id="snap-path" class="ec2-input" style="flex:1" value="'+esc((dests[0]||{}).path||(dests[0]||{}).bucket||'')+'"><button type="button" class="ec2-btn ec2-btn-sm" onclick="openFsBrowser()">Browse</button></div></div>';
        html += '<div class="ec2-form-actions"><button class="ec2-btn ec2-btn-primary" onclick="submitSnapshot()">Create snapshot</button><span id="snap-status"></span></div>';
        document.getElementById('snap-modal-body').innerHTML = html;
        if(presetDest==='s3') onSnapDestChange();
    });
}
function onSnapDestChange(){var s=document.getElementById('snap-dest'),o=s.options[s.selectedIndex];document.getElementById('snap-path').value=o.dataset.path||'';}
function submitSnapshot(){
    var st=document.getElementById('snap-status'); st.textContent='Creating...'; st.className='';
    var s=document.getElementById('snap-dest'),o=s.options[s.selectedIndex];
    vmPost('snapshot-to-dest',{host:snapCtx.host,name:snapCtx.name,snapshot_name:document.getElementById('snap-name').value,dest_type:o.dataset.type,dest_path:document.getElementById('snap-path').value}).then(function(d){
        if(d.error){st.textContent=d.error;st.className='ec2-danger';}else{st.textContent=d.message||'Done';st.className='ec2-success';ssToast('Snapshot created','success');}
    });
}

// ── Filesystem Browser ──
function openFsBrowser(){openModal('fs-modal');browsePath(snapCtx.host,'/');}
function browsePath(host,path){
    document.getElementById('fs-modal-body').innerHTML='<p class="ec2-loading">Loading...</p>';
    vmApi('browse-remote-fs',{host:host,path:path}).then(function(d){
        var html='<div style="margin-bottom:.5rem"><code>'+esc(d.path)+'</code></div><div style="max-height:400px;overflow-y:auto"><table class="ec2-grid"><tr><th>Name</th><th>Type</th><th></th></tr>';
        if(path!=='/'){var parent=path.replace(/\/[^/]+\/?$/,'/')||'/'; html+='<tr><td><a href="#" onclick="browsePath(\''+esc(host)+'\',\''+esc(parent)+'\');return false">..</a></td><td>dir</td><td></td></tr>';}
        (d.entries||[]).forEach(function(e){var full=path.replace(/\/$/,'')+'/'+e.name;
            if(e.type==='dir') html+='<tr><td><a href="#" onclick="browsePath(\''+esc(host)+'\',\''+esc(full)+'/\');return false"><strong>'+esc(e.name)+'/</strong></a></td><td>dir</td><td><button class="ec2-btn ec2-btn-sm" onclick="selectFsPath(\''+esc(full)+'/\')">Select</button></td></tr>';
            else html+='<tr><td>'+esc(e.name)+'</td><td>file</td><td></td></tr>';
        });
        html+='</table></div><div style="margin-top:.75rem"><button class="ec2-btn ec2-btn-primary" onclick="selectFsPath(\''+esc(path)+'\')">Use this directory</button></div>';
        document.getElementById('fs-modal-body').innerHTML=html;
    });
}
function selectFsPath(p){document.getElementById('snap-path').value=p;closeModal('fs-modal');}

// ── MC1M Modal (inline — launches from context menu) ──
function openMc1mModal(v){
    openModal('tpl-modal');
    var html='<div class="ec2-form-row"><label>MC1M Name</label><input id="tpl-name" class="ec2-input" value="'+esc(v.name)+'"></div>'
        +'<div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem;margin-bottom:.75rem"><div><label>OS Family</label><select id="tpl-os" class="ec2-input"><option value="linux">Linux</option><option value="windows">Windows</option><option value="bsd">BSD</option></select></div><div><label>OS Version</label><input id="tpl-ver" class="ec2-input" placeholder="Debian 13"></div></div>'
        +'<div class="ec2-form-row"><label>Default User</label><input id="tpl-user" class="ec2-input" value="dstjohn"></div>'
        +'<div class="ec2-form-actions"><button class="ec2-btn ec2-btn-primary" onclick="submitMc1m(\''+esc(v.host)+'\',\''+esc(v.name)+'\')">Create MC1M</button><span id="tpl-status"></span></div>';
    document.getElementById('tpl-modal-body').innerHTML=html;
}
function submitMc1m(host,name){
    var st=document.getElementById('tpl-status'); st.textContent='Saving...';
    vmPost('save-as-template',{host:host,name:name,template_name:document.getElementById('tpl-name').value,os_family:document.getElementById('tpl-os').value,os_version:document.getElementById('tpl-ver').value,default_user:document.getElementById('tpl-user').value}).then(function(d){
        if(d.error){st.textContent=d.error;st.className='ec2-danger';}else{st.textContent=d.message||'Created';st.className='ec2-success';ssToast('MC1M created','success');loadMc1ms();}
    });
}

// ── Init called from post-footer script ──
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>
loadInstances();
var pollTimer = setInterval(loadInstances, 15000);
</script>

<?php
$page_id = 'dns'; $page_title = 'MC1 DNS';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . "/app/inc/infra-hosts.php";
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<style>
/* ── DNS Dashboard Styles ── */
.dns-cluster-deck { display:grid; grid-template-columns:repeat(3,1fr); gap:1rem; margin-bottom:1.25rem; }
.dns-server-card { background:var(--bg-white); border:1px solid var(--border-light); border-radius:12px; padding:1.1rem 1.25rem; box-shadow:var(--shadow-soft); transition:all .2s ease; position:relative; overflow:hidden; }
.dns-server-card:hover { box-shadow:0 8px 24px rgba(0,0,0,.1); border-color:var(--mcaster-blue); transform:translateY(-2px); }
.dns-server-card::before { content:''; position:absolute; top:0; left:0; right:0; height:3px; }
.dns-server-card.primary::before { background:linear-gradient(90deg,#3b82f6,#06b6d4); }
.dns-server-card.secondary::before { background:linear-gradient(90deg,#8b5cf6,#a78bfa); }
.dns-server-card.tertiary::before { background:linear-gradient(90deg,#f59e0b,#fbbf24); }
.dns-card-header { display:flex; align-items:center; gap:.75rem; margin-bottom:.75rem; }
.dns-card-icon { flex-shrink:0; }
.dns-card-info { flex:1; min-width:0; }
.dns-card-name { font-weight:700; font-size:.92rem; color:var(--text-primary); }
.dns-card-role { font-size:.72rem; font-weight:600; text-transform:uppercase; letter-spacing:.06em; margin-top:.1rem; }
.dns-card-role.primary { color:#3b82f6; }
.dns-card-role.secondary { color:#8b5cf6; }
.dns-card-role.tertiary { color:#f59e0b; }
.dns-card-status { display:flex; align-items:center; gap:.35rem; }
.dns-status-dot { width:10px; height:10px; border-radius:50%; background:#22c55e; box-shadow:0 0 6px rgba(34,197,94,.5); animation:pulse-dot 2s ease-in-out infinite; }
.dns-status-dot.offline { background:#ef4444; box-shadow:0 0 6px rgba(239,68,68,.5); animation:none; }
.dns-status-dot.unknown { background:#9ca3af; box-shadow:none; animation:none; }
@keyframes pulse-dot { 0%,100%{opacity:1} 50%{opacity:.5} }
.dns-card-meta { display:grid; grid-template-columns:1fr 1fr; gap:.4rem .8rem; font-size:.78rem; }
.dns-card-meta dt { color:var(--text-light); font-weight:500; }
.dns-card-meta dd { color:var(--text-primary); font-weight:600; font-family:var(--mono); font-size:.76rem; margin:0; }

/* ── Stats Row ── */
.dns-stats-row { display:grid; grid-template-columns:repeat(4,1fr); gap:.75rem; margin-bottom:1.25rem; }
.dns-stat { background:var(--bg-white); border:1px solid var(--border-light); border-radius:10px; padding:.85rem 1rem; display:flex; align-items:center; gap:.75rem; box-shadow:var(--shadow-soft); transition:all .2s; }
.dns-stat:hover { box-shadow:var(--shadow-medium); transform:translateY(-1px); }
.dns-stat-icon { flex-shrink:0; }
.dns-stat-content { flex:1; }
.dns-stat-value { font-size:1.5rem; font-weight:800; background:var(--gradient-brand); -webkit-background-clip:text; -webkit-text-fill-color:transparent; background-clip:text; line-height:1.1; }
.dns-stat-label { font-size:.72rem; color:var(--text-secondary); font-weight:500; margin-top:.1rem; }

/* ── Zone Grid ── */
.dns-zone-toolbar { display:flex; justify-content:space-between; align-items:center; margin-bottom:.6rem; gap:.5rem; flex-wrap:wrap; }
.dns-zone-toolbar-left { display:flex; gap:.4rem; align-items:center; flex-wrap:wrap; }
.dns-zone-toolbar-right { display:flex; gap:.4rem; align-items:center; }
.dns-zone-filter { padding:.38rem .65rem; font-size:.82rem; border:1px solid var(--border-medium); border-radius:4px; background:var(--bg-white); color:var(--text-primary); min-width:260px; }
.dns-zone-filter::placeholder { color:var(--text-light); }

/* Zone source badges */
.dns-badge { display:inline-flex; align-items:center; gap:3px; padding:.15rem .5rem; border-radius:4px; font-size:.68rem; font-weight:700; letter-spacing:.03em; white-space:nowrap; }
.dns-badge-bind { background:rgba(59,130,246,.1); color:#2563eb; border:1px solid rgba(59,130,246,.2); }
.dns-badge-ad { background:rgba(139,92,246,.1); color:#7c3aed; border:1px solid rgba(139,92,246,.2); }
.dns-badge-master { background:rgba(34,197,94,.08); color:#16a34a; }
.dns-badge-slave { background:rgba(245,158,11,.08); color:#b45309; }
.dns-badge-forward { background:rgba(6,182,212,.08); color:#0891b2; }
.dns-badge-stub { background:rgba(156,163,175,.1); color:#6b7280; }

/* Record type pill badges */
.dns-rtype { display:inline-flex; align-items:center; justify-content:center; min-width:38px; padding:.12rem .4rem; border-radius:4px; font-size:.65rem; font-weight:700; font-family:var(--mono); letter-spacing:.04em; }
.dns-rtype-a { background:#dbeafe; color:#1d4ed8; }
.dns-rtype-aaaa { background:#e0e7ff; color:#4338ca; }
.dns-rtype-cname { background:#d1fae5; color:#065f46; }
.dns-rtype-mx { background:#fce7f3; color:#9d174d; }
.dns-rtype-txt { background:#fef3c7; color:#92400e; }
.dns-rtype-srv { background:#ede9fe; color:#5b21b6; }
.dns-rtype-ns { background:#f0fdf4; color:#166534; }
.dns-rtype-ptr { background:#fff1f2; color:#9f1239; }
.dns-rtype-soa { background:#f1f5f9; color:#334155; }
.dns-rtype-caa { background:#fdf4ff; color:#86198f; }

/* ── Quick Actions Section ── */
.dns-quick-actions { display:grid; grid-template-columns:1fr 1fr; gap:1rem; margin-top:1.25rem; }
.dns-action-card { background:var(--bg-white); border:1px solid var(--border-light); border-radius:10px; padding:1.1rem 1.25rem; box-shadow:var(--shadow-soft); }
.dns-action-card h3 { font-size:.9rem; font-weight:700; margin-bottom:.65rem; display:flex; align-items:center; gap:.5rem; }
.dns-action-card .ec2-form-row { margin-bottom:.55rem; }
.dns-action-card .ec2-form-row label { font-size:.78rem; font-weight:600; margin-bottom:.2rem; display:block; color:var(--text-secondary); }
.dns-action-card .ec2-input { font-size:.82rem; padding:.38rem .6rem; }
.dns-inline-form { display:grid; grid-template-columns:1fr; gap:.5rem; }
.dns-inline-row { display:grid; grid-template-columns:repeat(auto-fit, minmax(110px, 1fr)); gap:.5rem; }
.dns-action-links { display:flex; flex-direction:column; gap:.5rem; }
.dns-action-link { display:flex; align-items:center; gap:.6rem; padding:.55rem .75rem; border:1px solid var(--border-light); border-radius:8px; text-decoration:none; color:var(--text-primary); font-size:.84rem; font-weight:500; transition:all .15s; }
.dns-action-link:hover { border-color:var(--mcaster-blue); background:rgba(14,165,233,.03); color:var(--mcaster-blue); }
.dns-action-link .dns-link-desc { font-size:.72rem; color:var(--text-light); font-weight:400; }

/* ── Zone row link ── */
.dns-zone-link { color:var(--primary, #0066cc); font-weight:600; text-decoration:none; cursor:pointer; }
.dns-zone-link:hover { text-decoration:underline; color:#004da0; }

/* ── Responsive ── */
@media (max-width:1100px) { .dns-cluster-deck { grid-template-columns:1fr; } .dns-stats-row { grid-template-columns:repeat(2,1fr); } .dns-quick-actions { grid-template-columns:1fr; } }
@media (max-width:768px) { .dns-stats-row { grid-template-columns:1fr; } }
</style>

<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar.php'; ?>

<main class="ec2-main">

<!-- ===== PAGE HEADER ===== -->
<div class="ec2-topbar">
    <h1 class="ec2-title">
        <svg class="si-title" viewBox="0 0 28 28">
            <defs>
                <linearGradient id="gDnsTitle" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#3b82f6"/><stop offset="1" stop-color="#06b6d4"/></linearGradient>
            </defs>
            <circle cx="14" cy="14" r="11" fill="none" stroke="url(#gDnsTitle)" stroke-width="2"/>
            <ellipse cx="14" cy="14" rx="5" ry="11" fill="none" stroke="url(#gDnsTitle)" stroke-width="1.5"/>
            <line x1="3" y1="14" x2="25" y2="14" stroke="url(#gDnsTitle)" stroke-width="1.2"/>
            <line x1="3" y1="9" x2="25" y2="9" stroke="url(#gDnsTitle)" stroke-width=".8" opacity=".4"/>
            <line x1="3" y1="19" x2="25" y2="19" stroke="url(#gDnsTitle)" stroke-width=".8" opacity=".4"/>
        </svg>
        MC1 DNS <span class="ec2-subtitle" id="dns-subtitle">Loading cluster status...</span>
    </h1>
</div>

<!-- ===== CLUSTER STATUS DECK ===== -->
<div class="dns-cluster-deck" id="dns-cluster-deck">

    <!-- Primary: mc1desktop -->
    <div class="dns-server-card primary">
        <div class="dns-card-header">
            <div class="dns-card-icon">
                <svg width="44" height="44" viewBox="0 0 44 44">
                    <defs>
                        <linearGradient id="gSrvPri" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#3b82f6"/><stop offset="1" stop-color="#1d4ed8"/></linearGradient>
                        <linearGradient id="gSrvPriGlobe" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient>
                        <filter id="fSrvShadow"><feDropShadow dx="0" dy="1" stdDeviation="1.5" flood-opacity=".15"/></filter>
                    </defs>
                    <rect x="4" y="6" width="36" height="12" rx="3" fill="url(#gSrvPri)" filter="url(#fSrvShadow)"/>
                    <rect x="8" y="9" width="6" height="3" rx="1" fill="#fff" opacity=".85"/>
                    <rect x="16" y="9.5" width="8" height="2" rx=".8" fill="#fff" opacity=".4"/>
                    <circle cx="34" cy="12" r="2.5" fill="#4ade80"/>
                    <rect x="4" y="22" width="36" height="12" rx="3" fill="url(#gSrvPri)" opacity=".7" filter="url(#fSrvShadow)"/>
                    <rect x="8" y="25" width="6" height="3" rx="1" fill="#fff" opacity=".85"/>
                    <rect x="16" y="25.5" width="8" height="2" rx=".8" fill="#fff" opacity=".4"/>
                    <circle cx="34" cy="28" r="2.5" fill="#4ade80" opacity=".7"/>
                    <circle cx="35" cy="6" r="8" fill="none" stroke="url(#gSrvPriGlobe)" stroke-width="1.2" opacity=".6"/>
                    <ellipse cx="35" cy="6" rx="3.5" ry="8" fill="none" stroke="url(#gSrvPriGlobe)" stroke-width=".8" opacity=".4"/>
                </svg>
            </div>
            <div class="dns-card-info">
                <div class="dns-card-name">mc1desktop</div>
                <div class="dns-card-role primary">Primary DNS + AD DC</div>
            </div>
            <div class="dns-card-status">
                <span class="dns-status-dot unknown" id="status-dot-primary"></span>
            </div>
        </div>
        <dl class="dns-card-meta">
            <dt>Software</dt><dd id="srv-primary-sw">BIND 9.18</dd>
            <dt>IP Address</dt><dd><?= h(infraHosts("homelab","hypervisor")[0]["ip"] ?? "10.3.3.179") ?></dd>
            <dt>Role</dt><dd>Master + Samba AD DLZ</dd>
            <dt>Stats Port</dt><dd>:8053</dd>
        </dl>
    </div>

    <!-- Secondary: mc1-kvm-1 -->
    <div class="dns-server-card secondary">
        <div class="dns-card-header">
            <div class="dns-card-icon">
                <svg width="44" height="44" viewBox="0 0 44 44">
                    <defs>
                        <linearGradient id="gSrvSec" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#8b5cf6"/><stop offset="1" stop-color="#6d28d9"/></linearGradient>
                    </defs>
                    <rect x="4" y="6" width="36" height="12" rx="3" fill="url(#gSrvSec)" filter="url(#fSrvShadow)"/>
                    <rect x="8" y="9" width="6" height="3" rx="1" fill="#fff" opacity=".85"/>
                    <rect x="16" y="9.5" width="8" height="2" rx=".8" fill="#fff" opacity=".4"/>
                    <circle cx="34" cy="12" r="2.5" fill="#4ade80"/>
                    <rect x="4" y="22" width="36" height="12" rx="3" fill="url(#gSrvSec)" opacity=".7" filter="url(#fSrvShadow)"/>
                    <rect x="8" y="25" width="6" height="3" rx="1" fill="#fff" opacity=".85"/>
                    <rect x="16" y="25.5" width="8" height="2" rx=".8" fill="#fff" opacity=".4"/>
                    <circle cx="34" cy="28" r="2.5" fill="#4ade80" opacity=".7"/>
                    <path d="M32 4l6 3-6 3V4z" fill="#a78bfa" opacity=".6"/>
                </svg>
            </div>
            <div class="dns-card-info">
                <div class="dns-card-name">mc1-kvm-1</div>
                <div class="dns-card-role secondary">Secondary DNS</div>
            </div>
            <div class="dns-card-status">
                <span class="dns-status-dot unknown" id="status-dot-secondary"></span>
            </div>
        </div>
        <dl class="dns-card-meta">
            <dt>Software</dt><dd>BIND 9.20</dd>
            <dt>IP Address</dt><dd>10.3.3.228</dd>
            <dt>Role</dt><dd>Slave / Zone Transfer</dd>
            <dt>Sync</dt><dd id="srv-secondary-sync">--</dd>
        </dl>
    </div>

    <!-- Tertiary: CASTERCLUB -->
    <div class="dns-server-card tertiary">
        <div class="dns-card-header">
            <div class="dns-card-icon">
                <svg width="44" height="44" viewBox="0 0 44 44">
                    <defs>
                        <linearGradient id="gSrvTer" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#f59e0b"/><stop offset="1" stop-color="#d97706"/></linearGradient>
                    </defs>
                    <rect x="4" y="6" width="36" height="12" rx="3" fill="url(#gSrvTer)" filter="url(#fSrvShadow)"/>
                    <rect x="8" y="9" width="6" height="3" rx="1" fill="#fff" opacity=".85"/>
                    <rect x="16" y="9.5" width="8" height="2" rx=".8" fill="#fff" opacity=".4"/>
                    <circle cx="34" cy="12" r="2.5" fill="#4ade80"/>
                    <rect x="4" y="22" width="36" height="12" rx="3" fill="url(#gSrvTer)" opacity=".7" filter="url(#fSrvShadow)"/>
                    <rect x="8" y="25" width="6" height="3" rx="1" fill="#fff" opacity=".85"/>
                    <rect x="16" y="25.5" width="8" height="2" rx=".8" fill="#fff" opacity=".4"/>
                    <circle cx="34" cy="28" r="2.5" fill="#4ade80" opacity=".7"/>
                    <circle cx="35" cy="38" r="5" fill="none" stroke="#fbbf24" stroke-width="1.2" opacity=".5"/>
                    <path d="M33 38h4M35 36v4" stroke="#fbbf24" stroke-width="1" stroke-linecap="round" opacity=".5"/>
                </svg>
            </div>
            <div class="dns-card-info">
                <div class="dns-card-name">CASTERCLUB</div>
                <div class="dns-card-role tertiary">Tertiary / Caching Forwarder</div>
            </div>
            <div class="dns-card-status">
                <span class="dns-status-dot unknown" id="status-dot-tertiary"></span>
            </div>
        </div>
        <dl class="dns-card-meta">
            <dt>Software</dt><dd>Unbound 1.24.2</dd>
            <dt>IP Address</dt><dd>10.3.2.152</dd>
            <dt>Role</dt><dd>Caching Forwarder</dd>
            <dt>Upstream</dt><dd><?= h(infraHosts("homelab","hypervisor")[0]["ip"] ?? "10.3.3.179") ?></dd>
        </dl>
    </div>
</div>

<!-- ===== STATS ROW ===== -->
<div class="dns-stats-row">
    <div class="dns-stat">
        <div class="dns-stat-icon">
            <svg width="36" height="36" viewBox="0 0 36 36">
                <defs><linearGradient id="gStatZone" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#3b82f6"/><stop offset="1" stop-color="#06b6d4"/></linearGradient></defs>
                <circle cx="18" cy="18" r="14" fill="none" stroke="url(#gStatZone)" stroke-width="2.5" opacity=".2"/>
                <circle cx="18" cy="18" r="14" fill="none" stroke="url(#gStatZone)" stroke-width="2.5" stroke-dasharray="88" stroke-dashoffset="22" stroke-linecap="round"/>
                <circle cx="18" cy="18" r="6" fill="url(#gStatZone)" opacity=".15"/>
                <text x="18" y="21" text-anchor="middle" fill="url(#gStatZone)" font-size="10" font-weight="800" id="stat-zones-ring">-</text>
            </svg>
        </div>
        <div class="dns-stat-content">
            <div class="dns-stat-value" id="stat-total-zones">--</div>
            <div class="dns-stat-label">Total Zones</div>
        </div>
    </div>
    <div class="dns-stat">
        <div class="dns-stat-icon">
            <svg width="36" height="36" viewBox="0 0 36 36">
                <defs><linearGradient id="gStatRec" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#22c55e"/><stop offset="1" stop-color="#16a34a"/></linearGradient></defs>
                <rect x="4" y="6" width="28" height="5" rx="2" fill="url(#gStatRec)" opacity=".25"/>
                <rect x="4" y="13" width="28" height="5" rx="2" fill="url(#gStatRec)" opacity=".45"/>
                <rect x="4" y="20" width="28" height="5" rx="2" fill="url(#gStatRec)" opacity=".65"/>
                <rect x="4" y="27" width="20" height="4" rx="1.5" fill="url(#gStatRec)" opacity=".35"/>
            </svg>
        </div>
        <div class="dns-stat-content">
            <div class="dns-stat-value" id="stat-total-records">--</div>
            <div class="dns-stat-label">Total Records</div>
        </div>
    </div>
    <div class="dns-stat">
        <div class="dns-stat-icon">
            <svg width="36" height="36" viewBox="0 0 36 36">
                <defs><linearGradient id="gStatBind" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#0ea5e9"/><stop offset="1" stop-color="#0369a1"/></linearGradient></defs>
                <rect x="5" y="5" width="26" height="26" rx="6" fill="url(#gStatBind)" opacity=".12"/>
                <text x="18" y="22" text-anchor="middle" fill="url(#gStatBind)" font-size="10" font-weight="800">B9</text>
            </svg>
        </div>
        <div class="dns-stat-content">
            <div class="dns-stat-value" id="stat-bind-status" style="font-size:1.1rem">--</div>
            <div class="dns-stat-label">BIND Status</div>
        </div>
    </div>
    <div class="dns-stat">
        <div class="dns-stat-icon">
            <svg width="36" height="36" viewBox="0 0 36 36">
                <defs><linearGradient id="gStatAd" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#8b5cf6"/><stop offset="1" stop-color="#6d28d9"/></linearGradient></defs>
                <path d="M18 3L6 9v9c0 8.3 5.1 16.1 12 18 6.9-1.9 12-9.7 12-18V9L18 3z" fill="url(#gStatAd)" opacity=".12"/>
                <path d="M18 8L10 12v6c0 5.3 3.3 10.3 8 11.5 4.7-1.2 8-6.2 8-11.5v-6L18 8z" fill="none" stroke="url(#gStatAd)" stroke-width="1.5"/>
                <path d="M14 18l2.5 2.5 5-5" fill="none" stroke="url(#gStatAd)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
        </div>
        <div class="dns-stat-content">
            <div class="dns-stat-value" id="stat-ad-status" style="font-size:1.1rem">--</div>
            <div class="dns-stat-label">AD DNS Status</div>
        </div>
    </div>
</div>

<!-- ===== ZONE INVENTORY ===== -->
<div class="ec2-grid-container" style="margin-bottom:1rem">
    <div style="padding:.65rem 1rem; border-bottom:1px solid var(--border-light); display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:.5rem;">
        <div style="display:flex; align-items:center; gap:.6rem;">
            <h2 style="font-size:.95rem; font-weight:700; margin:0; display:flex; align-items:center; gap:.4rem;">
                <svg width="18" height="18" viewBox="0 0 18 18"><defs><linearGradient id="gZoneHdr" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#3b82f6"/><stop offset="1" stop-color="#06b6d4"/></linearGradient></defs><circle cx="9" cy="9" r="7" fill="none" stroke="url(#gZoneHdr)" stroke-width="1.5"/><ellipse cx="9" cy="9" rx="3" ry="7" fill="none" stroke="url(#gZoneHdr)" stroke-width="1"/><line x1="2" y1="9" x2="16" y2="9" stroke="url(#gZoneHdr)" stroke-width=".8"/></svg>
                Hosted Zones <span class="ec2-count" id="zone-count">(0)</span>
            </h2>
            <input type="text" class="dns-zone-filter" id="zone-filter" placeholder="Filter zones by name, type, or source..." oninput="filterZones()">
        </div>
        <div style="display:flex; gap:.4rem; align-items:center;">
            <div class="ec2-dropdown">
                <button class="ec2-btn ec2-btn-primary" id="btn-create-zone">
                    <svg class="si-btn" viewBox="0 0 16 16" style="color:#fff"><path d="M8 3v10M3 8h10" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                    Create zone <span class="ec2-caret">&#9662;</span>
                </button>
                <div class="ec2-dropdown-menu" id="menu-create-zone">
                    <a href="#" onclick="showCreateZone('master'); return false;">
                        <svg class="si-menu" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#16a34a" stroke-width="1.3"/><ellipse cx="8" cy="8" rx="2.5" ry="6" fill="none" stroke="#16a34a" stroke-width="1"/><line x1="2" y1="8" x2="14" y2="8" stroke="#16a34a" stroke-width=".8"/></svg>
                        Master zone
                    </a>
                    <a href="#" onclick="showCreateZone('slave'); return false;">
                        <svg class="si-menu" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#8b5cf6" stroke-width="1.3"/><path d="M5 8h6M8 5l3 3-3 3" fill="none" stroke="#8b5cf6" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        Slave zone
                    </a>
                    <a href="#" onclick="showCreateZone('stub'); return false;">
                        <svg class="si-menu" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#6b7280" stroke-width="1.3" stroke-dasharray="3 2"/><circle cx="8" cy="8" r="2" fill="#6b7280" opacity=".4"/></svg>
                        Stub zone
                    </a>
                    <a href="#" onclick="showCreateZone('forward'); return false;">
                        <svg class="si-menu" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#0891b2" stroke-width="1.3"/><path d="M4 8h8M9 5l3 3-3 3" fill="none" stroke="#0891b2" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        Forward zone
                    </a>
                    <div class="ec2-dropdown-divider"></div>
                    <a href="#" onclick="showCreateZone('ad'); return false;">
                        <svg class="si-menu" viewBox="0 0 16 16"><path d="M8 2L3 4.5v4c0 3.6 2.1 7 5 8 2.9-.9 5-4.3 5-8v-4L8 2z" fill="none" stroke="#7c3aed" stroke-width="1.3"/><path d="M6 8l1.5 1.5 3-3" fill="none" stroke="#7c3aed" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        AD-integrated zone
                    </a>
                </div>
            </div>
            <button class="ec2-btn ec2-btn-danger" id="btn-delete-zones" disabled onclick="deleteSelectedZones()">
                <svg class="si-btn" viewBox="0 0 16 16"><path d="M4 4l8 8M12 4l-8 8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                Delete
            </button>
            <button class="ec2-btn" onclick="loadZones()">
                <svg class="si-btn" viewBox="0 0 16 16"><path d="M13 8A5 5 0 113 8" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M13 3v5h-5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                Refresh
            </button>
        </div>
    </div>
    <table class="ec2-grid" id="zone-grid">
        <thead>
            <tr>
                <th class="ec2-check-col"><input type="checkbox" id="zone-check-all" onchange="toggleZoneCheckAll()"></th>
                <th class="ec2-sortable" data-sort="name" onclick="sortZones('name')">Zone Name</th>
                <th class="ec2-sortable" data-sort="type" onclick="sortZones('type')">Type</th>
                <th class="ec2-sortable" data-sort="source" onclick="sortZones('source')">Source</th>
                <th class="ec2-sortable" data-sort="records" onclick="sortZones('records')">Records</th>
                <th class="ec2-sortable" data-sort="serial" onclick="sortZones('serial')">Serial</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody id="zone-tbody">
            <tr><td colspan="7" class="ec2-loading">Loading zones...</td></tr>
        </tbody>
    </table>
</div>

<!-- ===== QUICK ACTIONS ===== -->
<div class="dns-quick-actions">

    <!-- Add Record -->
    <div class="dns-action-card">
        <h3>
            <svg width="20" height="20" viewBox="0 0 20 20"><defs><linearGradient id="gAddRec" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#22c55e"/><stop offset="1" stop-color="#16a34a"/></linearGradient></defs><circle cx="10" cy="10" r="8" fill="url(#gAddRec)" opacity=".12"/><path d="M10 5v10M5 10h10" stroke="url(#gAddRec)" stroke-width="2" stroke-linecap="round"/></svg>
            Quick Add Record
        </h3>
        <form id="quick-add-form" onsubmit="quickAddRecord(event)">
            <div class="dns-inline-row">
                <div class="ec2-form-row">
                    <label>Zone</label>
                    <select id="qa-zone" class="ec2-input" style="font-size:.82rem"></select>
                </div>
                <div class="ec2-form-row">
                    <label>Hostname</label>
                    <input type="text" id="qa-name" class="ec2-input" required placeholder="myhost">
                </div>
                <div class="ec2-form-row">
                    <label>Type</label>
                    <select id="qa-type" class="ec2-input" style="font-size:.82rem">
                        <option>A</option><option>AAAA</option><option>CNAME</option><option>MX</option><option>TXT</option><option>SRV</option><option>NS</option><option>PTR</option>
                    </select>
                </div>
            </div>
            <div class="dns-inline-row">
                <div class="ec2-form-row">
                    <label>Value / Data</label>
                    <input type="text" id="qa-data" class="ec2-input" required placeholder="10.3.3.100">
                </div>
                <div class="ec2-form-row">
                    <label>TTL</label>
                    <input type="number" id="qa-ttl" class="ec2-input" value="300" min="60">
                </div>
                <div class="ec2-form-row" style="display:flex; align-items:flex-end;">
                    <button type="submit" class="ec2-btn ec2-btn-primary" style="width:100%; justify-content:center;">
                        <svg class="si-btn" viewBox="0 0 16 16" style="color:#fff"><path d="M8 3v10M3 8h10" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                        Add Record
                    </button>
                </div>
            </div>
        </form>
        <div id="qa-result" style="margin-top:.4rem; font-size:.82rem;"></div>
    </div>

    <!-- DNS Lookup + Navigation -->
    <div class="dns-action-card">
        <h3>
            <svg width="20" height="20" viewBox="0 0 20 20"><defs><linearGradient id="gLookup" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#0ea5e9"/><stop offset="1" stop-color="#0369a1"/></linearGradient></defs><circle cx="8.5" cy="8.5" r="5.5" fill="none" stroke="url(#gLookup)" stroke-width="2"/><line x1="12.5" y1="12.5" x2="17" y2="17" stroke="url(#gLookup)" stroke-width="2.5" stroke-linecap="round"/></svg>
            DNS Lookup
        </h3>
        <form id="lookup-form" onsubmit="dnsLookup(event)" style="margin-bottom:.75rem;">
            <div class="dns-inline-row">
                <div class="ec2-form-row" style="flex:1;">
                    <label>Hostname or IP</label>
                    <input type="text" id="lookup-host" class="ec2-input" placeholder="kube-admin.bthlcorp.local" required>
                </div>
                <div class="ec2-form-row" style="display:flex; align-items:flex-end; max-width:120px;">
                    <button type="submit" class="ec2-btn ec2-btn-primary" style="width:100%; justify-content:center;">Resolve</button>
                </div>
            </div>
        </form>
        <div id="lookup-result" style="margin-bottom:.75rem;"></div>

        <div class="dns-action-links">
            <a href="/dns-health.php" class="dns-action-link">
                <svg width="22" height="22" viewBox="0 0 22 22"><defs><linearGradient id="gHealth" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#22c55e"/><stop offset="1" stop-color="#16a34a"/></linearGradient></defs><circle cx="11" cy="11" r="9" fill="url(#gHealth)" opacity=".12"/><path d="M4 11h3l2-4 3 8 2-4h4" fill="none" stroke="url(#gHealth)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <div>
                    <div>DNS Health &amp; Metrics</div>
                    <div class="dns-link-desc">Query stats, latency, cache hit rates</div>
                </div>
            </a>
            <a href="/dns-zones.php" class="dns-action-link">
                <svg width="22" height="22" viewBox="0 0 22 22"><defs><linearGradient id="gZoneMgr" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#3b82f6"/><stop offset="1" stop-color="#1d4ed8"/></linearGradient></defs><circle cx="11" cy="11" r="9" fill="none" stroke="url(#gZoneMgr)" stroke-width="1.5"/><ellipse cx="11" cy="11" rx="4" ry="9" fill="none" stroke="url(#gZoneMgr)" stroke-width="1.2"/><line x1="2" y1="11" x2="20" y2="11" stroke="url(#gZoneMgr)" stroke-width="1"/><line x1="2" y1="7" x2="20" y2="7" stroke="url(#gZoneMgr)" stroke-width=".6" opacity=".4"/><line x1="2" y1="15" x2="20" y2="15" stroke="url(#gZoneMgr)" stroke-width=".6" opacity=".4"/></svg>
                <div>
                    <div>Zone Management</div>
                    <div class="dns-link-desc">Full record editor, bulk operations, zone transfers</div>
                </div>
            </a>
        </div>
    </div>
</div>

<!-- ===== CREATE ZONE MODAL ===== -->
<div class="ss-modal" id="modal-create-zone" style="display:none;">
    <div class="ss-modal-content" style="max-width:520px;">
        <div class="ss-modal-header">
            <h2 id="create-zone-title">Create Master Zone</h2>
            <button class="ss-modal-close" onclick="closeModal('modal-create-zone')">&times;</button>
        </div>
        <form id="create-zone-form" onsubmit="createZone(event)">
            <input type="hidden" id="cz-type" value="master">
            <div class="ec2-form-row">
                <label>Zone Name</label>
                <input type="text" id="cz-name" class="ec2-input" required placeholder="example.local">
            </div>
            <div class="ec2-form-row">
                <label>Source</label>
                <select id="cz-source" class="ec2-input">
                    <option value="bind">BIND</option>
                    <option value="ad">Active Directory (Samba)</option>
                </select>
            </div>
            <div class="ec2-form-actions">
                <button type="submit" class="ec2-btn ec2-btn-primary">Create Zone</button>
                <button type="button" class="ec2-btn" onclick="closeModal('modal-create-zone')">Cancel</button>
            </div>
        </form>
    </div>
</div>

</main>
</div>

<script src="/app/js/vms-icons.js"></script>
<script src="/app/js/vms-core.js"></script>
<script>
/* ══════════════════════════════════════════════════════════════
   MC1 DNS Dashboard — JavaScript Controller
   ══════════════════════════════════════════════════════════════ */

var DNS_API = '/api/dns/v1/index.php';
var _allZones = [];
var _sortCol = 'name';
var _sortAsc = true;
var _selectedZones = new Set();

/* ── API Helpers ── */

function dnsGet(action, params) {
    var url = DNS_API + '?action=' + action;
    if (params) Object.keys(params).forEach(function(k) {
        url += '&' + k + '=' + encodeURIComponent(params[k]);
    });
    return ssApi('GET', url);
}

function dnsPost(action, body) {
    return fetch(DNS_API + '?action=' + action, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: Object.keys(body).map(function(k) {
            return k + '=' + encodeURIComponent(body[k]);
        }).join('&')
    }).then(function(r) { return r.json(); });
}

/* ── Zone Icons (inline SVG) ── */

function zoneTypeIcon(type) {
    type = (type || '').toLowerCase();
    if (type === 'slave')   return '<svg class="si" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#8b5cf6" stroke-width="1.3"/><path d="M5 8h6M8 5l3 3-3 3" fill="none" stroke="#8b5cf6" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    if (type === 'forward') return '<svg class="si" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#0891b2" stroke-width="1.3"/><path d="M4 8h8M9 5l3 3-3 3" fill="none" stroke="#0891b2" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    if (type === 'stub')    return '<svg class="si" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#6b7280" stroke-width="1.3" stroke-dasharray="3 2"/><circle cx="8" cy="8" r="2" fill="#6b7280" opacity=".4"/></svg>';
    // master / default
    return '<svg class="si" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#16a34a" stroke-width="1.3"/><ellipse cx="8" cy="8" rx="2.5" ry="6" fill="none" stroke="#16a34a" stroke-width="1"/><line x1="2" y1="8" x2="14" y2="8" stroke="#16a34a" stroke-width=".8"/></svg>';
}

function sourceIcon(source) {
    if (source === 'ad') return '<svg class="si" viewBox="0 0 16 16"><path d="M8 2L3 4.5v4c0 3.6 2.1 7 5 8 2.9-.9 5-4.3 5-8v-4L8 2z" fill="none" stroke="#7c3aed" stroke-width="1.2"/><path d="M6 8.5l1.2 1.2 2.5-2.5" fill="none" stroke="#7c3aed" stroke-width="1" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    return '<svg class="si" viewBox="0 0 16 16"><rect x="3" y="3" width="10" height="10" rx="2" fill="none" stroke="#2563eb" stroke-width="1.2"/><text x="8" y="10.5" text-anchor="middle" fill="#2563eb" font-size="5.5" font-weight="800">B</text></svg>';
}

function sourceBadge(source) {
    if (source === 'ad') return '<span class="dns-badge dns-badge-ad">' + sourceIcon('ad') + 'Samba AD</span>';
    return '<span class="dns-badge dns-badge-bind">' + sourceIcon('bind') + 'BIND</span>';
}

function typeBadge(type) {
    type = (type || 'master').toLowerCase();
    var cls = 'dns-badge-' + type;
    return '<span class="dns-badge ' + cls + '">' + zoneTypeIcon(type) + type.charAt(0).toUpperCase() + type.slice(1) + '</span>';
}

function rtypeBadge(rtype) {
    rtype = (rtype || '').toUpperCase();
    var cls = 'dns-rtype dns-rtype-' + rtype.toLowerCase();
    return '<span class="' + cls + '">' + esc(rtype) + '</span>';
}

/* ── Detect reverse zone ── */
function isReverse(name) {
    return (name || '').indexOf('.in-addr.arpa') !== -1 || (name || '').indexOf('.ip6.arpa') !== -1;
}

/* ── Load Zones ── */

function loadZones() {
    document.getElementById('zone-tbody').innerHTML = '<tr><td colspan="7" class="ec2-loading">Loading zones...</td></tr>';
    dnsGet('zones').then(function(d) {
        if (!d || d.error) {
            document.getElementById('zone-tbody').innerHTML = '<tr><td colspan="7" class="ec2-loading" style="color:var(--red)">Failed to load zones: ' + esc(d ? d.error : 'No response') + '</td></tr>';
            return;
        }
        _allZones = d.zones || [];
        var totalRecords = 0;
        _allZones.forEach(function(z) { totalRecords += (z.record_count || 0); });

        // Update stats
        document.getElementById('stat-total-zones').textContent = _allZones.length;
        document.getElementById('stat-total-records').textContent = totalRecords;
        document.getElementById('stat-zones-ring').textContent = _allZones.length;
        document.getElementById('zone-count').textContent = '(' + _allZones.length + ')';
        document.getElementById('dns-subtitle').textContent = _allZones.length + ' hosted zones \u00b7 ' + totalRecords + ' records managed';

        // Count sources
        var bindCount = 0, adCount = 0;
        _allZones.forEach(function(z) { if (z.source === 'ad') adCount++; else bindCount++; });

        // Populate zone dropdown in quick add
        var sel = document.getElementById('qa-zone');
        sel.innerHTML = '';
        _allZones.forEach(function(z) {
            sel.innerHTML += '<option value="' + esc(z.name) + '">' + esc(z.name) + '</option>';
        });

        renderZones();
    });
}

function renderZones() {
    var zones = _allZones.slice();
    var filter = (document.getElementById('zone-filter').value || '').toLowerCase();

    // Filter
    if (filter) {
        zones = zones.filter(function(z) {
            return (z.name || '').toLowerCase().indexOf(filter) !== -1 ||
                   (z.type || '').toLowerCase().indexOf(filter) !== -1 ||
                   (z.source || '').toLowerCase().indexOf(filter) !== -1;
        });
    }

    // Sort
    zones.sort(function(a, b) {
        var va = (a[_sortCol] || ''), vb = (b[_sortCol] || '');
        if (_sortCol === 'records') { va = a.record_count || 0; vb = b.record_count || 0; }
        if (typeof va === 'number') return _sortAsc ? va - vb : vb - va;
        va = String(va).toLowerCase(); vb = String(vb).toLowerCase();
        return _sortAsc ? va.localeCompare(vb) : vb.localeCompare(va);
    });

    var html = '';
    if (zones.length === 0) {
        html = '<tr><td colspan="7" class="ec2-empty">No zones found' + (filter ? ' matching "' + esc(filter) + '"' : '') + '</td></tr>';
    } else {
        zones.forEach(function(z) {
            var checked = _selectedZones.has(z.name) ? ' checked' : '';
            var rev = isReverse(z.name);
            var zoneIcon = rev ?
                '<svg class="si" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="none" stroke="#9f1239" stroke-width="1.3"/><path d="M11 8H5M8 11l-3-3 3-3" fill="none" stroke="#9f1239" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round"/></svg>' :
                (z.source === 'ad' ?
                    '<svg class="si" viewBox="0 0 16 16"><path d="M8 2L3 4.5v4c0 3.6 2.1 7 5 8 2.9-.9 5-4.3 5-8v-4L8 2z" fill="none" stroke="#7c3aed" stroke-width="1.2"/><line x1="8" y1="5" x2="8" y2="8" stroke="#7c3aed" stroke-width="1"/><line x1="6" y1="8" x2="10" y2="8" stroke="#7c3aed" stroke-width="1"/><line x1="6" y1="8" x2="6" y2="11" stroke="#7c3aed" stroke-width="1"/><line x1="10" y1="8" x2="10" y2="11" stroke="#7c3aed" stroke-width="1"/></svg>' :
                    zoneTypeIcon(z.type));

            html += '<tr class="ec2-row" data-zone="' + esc(z.name) + '">'
                + '<td class="ec2-check-col"><input type="checkbox" class="zone-check" value="' + esc(z.name) + '"' + checked + ' onchange="toggleZoneCheck(this)"></td>'
                + '<td>' + zoneIcon + '<a class="dns-zone-link" href="/dns-zones.php?zone=' + encodeURIComponent(z.name) + '">' + esc(z.name) + '</a></td>'
                + '<td>' + typeBadge(z.type) + '</td>'
                + '<td>' + sourceBadge(z.source) + '</td>'
                + '<td class="ec2-mono">' + (z.record_count || 0) + '</td>'
                + '<td class="ec2-mono" style="font-size:.74rem;">' + esc(z.serial || '--') + '</td>'
                + '<td>'
                + '<a href="/dns-zones.php?zone=' + encodeURIComponent(z.name) + '" class="ec2-btn ec2-btn-sm" style="font-size:.72rem;">Browse</a>'
                + '</td>'
                + '</tr>';
        });
    }
    document.getElementById('zone-tbody').innerHTML = html;
    updateDeleteBtn();
}

function filterZones() { renderZones(); }

function sortZones(col) {
    if (_sortCol === col) { _sortAsc = !_sortAsc; } else { _sortCol = col; _sortAsc = true; }
    // Update sort indicators
    document.querySelectorAll('#zone-grid .ec2-sortable').forEach(function(th) {
        th.classList.remove('sort-asc', 'sort-desc');
        if (th.dataset.sort === _sortCol) th.classList.add(_sortAsc ? 'sort-asc' : 'sort-desc');
    });
    renderZones();
}

/* ── Zone Selection ── */

function toggleZoneCheckAll() {
    var checked = document.getElementById('zone-check-all').checked;
    document.querySelectorAll('.zone-check').forEach(function(cb) {
        cb.checked = checked;
        if (checked) _selectedZones.add(cb.value); else _selectedZones.delete(cb.value);
    });
    updateDeleteBtn();
}

function toggleZoneCheck(cb) {
    if (cb.checked) _selectedZones.add(cb.value); else _selectedZones.delete(cb.value);
    updateDeleteBtn();
}

function updateDeleteBtn() {
    document.getElementById('btn-delete-zones').disabled = _selectedZones.size === 0;
}

/* ── Create Zone ── */

function showCreateZone(type) {
    document.getElementById('cz-type').value = type;
    var labels = { master:'Master Zone', slave:'Slave Zone', stub:'Stub Zone', forward:'Forward Zone', ad:'AD-Integrated Zone' };
    document.getElementById('create-zone-title').textContent = 'Create ' + (labels[type] || 'Zone');
    if (type === 'ad') {
        document.getElementById('cz-source').value = 'ad';
    } else {
        document.getElementById('cz-source').value = 'bind';
    }
    closeDropdowns();
    openModal('modal-create-zone');
}

function createZone(e) {
    e.preventDefault();
    var zone = document.getElementById('cz-name').value.trim();
    var type = document.getElementById('cz-type').value;
    var source = document.getElementById('cz-source').value;
    if (!zone) return;

    dnsPost('create-zone', { zone: zone, type: type, source: source }).then(function(d) {
        if (d.error) {
            ssToast('Failed: ' + d.error, 'error');
        } else {
            ssToast('Zone "' + zone + '" created', 'success');
            closeModal('modal-create-zone');
            document.getElementById('cz-name').value = '';
            loadZones();
        }
    });
}

/* ── Delete Zones ── */

function deleteSelectedZones() {
    if (_selectedZones.size === 0) return;
    var names = Array.from(_selectedZones);
    if (!confirm('Delete ' + names.length + ' zone(s)?\n\n' + names.join('\n') + '\n\nThis cannot be undone.')) return;

    var promises = names.map(function(name) {
        var z = _allZones.find(function(zz) { return zz.name === name; });
        var source = z ? z.source : 'bind';
        return dnsPost('delete-zone', { zone: name, source: source });
    });
    Promise.all(promises).then(function() {
        ssToast(names.length + ' zone(s) deleted', 'success');
        _selectedZones.clear();
        loadZones();
    });
}

/* ── Server Status ── */

function loadServerStatus() {
    dnsGet('server-status').then(function(d) {
        if (!d) return;
        var bind = d.bind || {};
        var samba = d.samba || {};

        // Primary dot
        var priDot = document.getElementById('status-dot-primary');
        if (bind.status === 'active') { priDot.classList.remove('unknown','offline'); }
        else { priDot.classList.remove('unknown'); priDot.classList.add('offline'); }

        // Secondary dot -- we can infer from BIND being active on primary
        var secDot = document.getElementById('status-dot-secondary');
        secDot.classList.remove('unknown');

        // Tertiary dot
        var terDot = document.getElementById('status-dot-tertiary');
        terDot.classList.remove('unknown');

        // BIND status stat
        var bindEl = document.getElementById('stat-bind-status');
        if (bind.status === 'active') {
            bindEl.textContent = 'Active';
            bindEl.style.cssText = 'font-size:1.1rem; -webkit-text-fill-color:#16a34a; color:#16a34a;';
        } else {
            bindEl.textContent = bind.status || 'Unknown';
            bindEl.style.cssText = 'font-size:1.1rem; -webkit-text-fill-color:#ef4444; color:#ef4444;';
        }

        // BIND version
        if (bind.version) {
            document.getElementById('srv-primary-sw').textContent = bind.version;
        }

        // AD status stat
        var adEl = document.getElementById('stat-ad-status');
        if (samba.status === 'active') {
            adEl.textContent = 'Active';
            adEl.style.cssText = 'font-size:1.1rem; -webkit-text-fill-color:#16a34a; color:#16a34a;';
        } else {
            adEl.textContent = samba.status || 'Unknown';
            adEl.style.cssText = 'font-size:1.1rem; -webkit-text-fill-color:#ef4444; color:#ef4444;';
        }
    });
}

/* ── Quick Add Record ── */

function quickAddRecord(e) {
    e.preventDefault();
    var zone = document.getElementById('qa-zone').value;
    var name = document.getElementById('qa-name').value.trim();
    var type = document.getElementById('qa-type').value;
    var data = document.getElementById('qa-data').value.trim();
    var ttl = document.getElementById('qa-ttl').value;

    if (!zone || !name || !data) { ssToast('Fill all required fields', 'error'); return; }

    dnsPost('add-record', { zone: zone, name: name, type: type, data: data, ttl: ttl }).then(function(d) {
        var el = document.getElementById('qa-result');
        if (d.error) {
            el.innerHTML = '<span style="color:var(--red)">' + esc(d.error) + '</span>';
            ssToast('Failed to add record', 'error');
        } else {
            el.innerHTML = '<span style="color:#16a34a">' + esc(d.output || 'Record added successfully') + '</span>';
            ssToast(type + ' record added to ' + zone, 'success');
            document.getElementById('qa-name').value = '';
            document.getElementById('qa-data').value = '';
            // Refresh zones to update record counts
            loadZones();
        }
    });
}

/* ── DNS Lookup ── */

function dnsLookup(e) {
    e.preventDefault();
    var host = document.getElementById('lookup-host').value.trim();
    if (!host) return;
    var el = document.getElementById('lookup-result');
    el.innerHTML = '<span class="ec2-muted">Resolving...</span>';

    dnsGet('lookup', { host: host }).then(function(d) {
        if (!d) { el.innerHTML = '<span style="color:var(--red)">Lookup failed</span>'; return; }
        var html = '<table class="ec2-grid" style="font-size:.8rem;">'
            + '<thead><tr><th>Query</th><th>A</th><th>AAAA</th><th>CNAME</th><th>MX</th><th>PTR</th></tr></thead>'
            + '<tr>'
            + '<td><code style="font-size:.76rem;">' + esc(d.host || host) + '</code></td>'
            + '<td><code style="font-size:.76rem;">' + esc(d.a || 'NXDOMAIN') + '</code></td>'
            + '<td><code style="font-size:.76rem;">' + esc(d.aaaa || '-') + '</code></td>'
            + '<td><code style="font-size:.76rem;">' + esc(d.cname || '-') + '</code></td>'
            + '<td><code style="font-size:.76rem;">' + esc(d.mx || '-') + '</code></td>'
            + '<td><code style="font-size:.76rem;">' + esc(d.ptr || '-') + '</code></td>'
            + '</tr></table>';
        el.innerHTML = html;
    });
}

/* ── Dropdown Toggle ── */

function closeDropdowns() {
    document.querySelectorAll('.ec2-dropdown-menu').forEach(function(m) { m.classList.remove('show'); });
}

document.addEventListener('click', function(e) {
    // Toggle dropdown
    var btn = e.target.closest('.ec2-dropdown > .ec2-btn');
    if (btn) {
        e.preventDefault();
        var menu = btn.nextElementSibling;
        var isOpen = menu.classList.contains('show');
        closeDropdowns();
        if (!isOpen) menu.classList.add('show');
        return;
    }
    // Close if clicking outside
    if (!e.target.closest('.ec2-dropdown-menu')) {
        closeDropdowns();
    }
});

/* ── Modal helpers ── */

function openModal(id) {
    document.getElementById(id).style.display = 'flex';
}

function closeModal(id) {
    document.getElementById(id).style.display = 'none';
}

/* ── Init ── */

window.addEventListener('load', function() {
    loadZones();
    loadServerStatus();
});
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

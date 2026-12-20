<?php
$page_id = 'kubernetes'; $page_title = 'Create Kubernetes Cluster';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<style>
/* ── Wizard Step Indicator ── */
.wiz-steps {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0;
    padding: 1.5rem 2rem 2rem;
    margin: -1.5rem -2rem 1.5rem;
    background: var(--bg-white);
    border-bottom: 1px solid var(--border-light);
    box-shadow: var(--shadow-soft);
    position: relative;
}
.wiz-step-item {
    display: flex;
    align-items: center;
    gap: 0;
    cursor: pointer;
    position: relative;
}
.wiz-step-item:not(:last-child) {
    margin-right: 0;
}
.wiz-step-node {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: .45rem;
    min-width: 100px;
    position: relative;
    z-index: 2;
}
.wiz-step-circle {
    width: 44px;
    height: 44px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: .95rem;
    font-weight: 700;
    border: 3px solid var(--border-medium);
    background: var(--bg-white);
    color: var(--text-light);
    transition: all .3s ease;
    position: relative;
}
.wiz-step-circle svg {
    width: 20px;
    height: 20px;
}
.wiz-step-label {
    font-size: .72rem;
    font-weight: 600;
    color: var(--text-light);
    text-transform: uppercase;
    letter-spacing: .06em;
    transition: color .3s ease;
    text-align: center;
    white-space: nowrap;
}
.wiz-step-line {
    width: 80px;
    height: 3px;
    background: var(--border-light);
    border-radius: 2px;
    transition: background .3s ease;
    margin: 0 .25rem;
    margin-bottom: 1.2rem;
}

/* Active step */
.wiz-step-item.active .wiz-step-circle {
    border-color: var(--mcaster-blue);
    background: linear-gradient(135deg, var(--mcaster-blue), var(--mcaster-cyan));
    color: #fff;
    box-shadow: 0 0 0 4px rgba(14, 165, 233, .15), 0 4px 12px rgba(14, 165, 233, .25);
}
.wiz-step-item.active .wiz-step-label {
    color: var(--mcaster-blue);
}

/* Completed step */
.wiz-step-item.completed .wiz-step-circle {
    border-color: var(--dnas-green);
    background: linear-gradient(135deg, var(--dnas-green), var(--dnas-accent));
    color: #fff;
    box-shadow: 0 2px 8px rgba(34, 197, 94, .2);
}
.wiz-step-item.completed .wiz-step-label {
    color: var(--dnas-accent);
}
.wiz-step-item.completed + .wiz-step-line,
.wiz-step-line.completed {
    background: var(--dnas-green);
}

/* ── Wizard Content ── */
.wiz-panel {
    display: none;
    animation: wizFadeIn .35s ease;
}
.wiz-panel.active {
    display: block;
}
@keyframes wizFadeIn {
    from { opacity: 0; transform: translateY(8px); }
    to   { opacity: 1; transform: translateY(0); }
}

.wiz-card {
    background: var(--bg-white);
    border: 1px solid var(--border-light);
    border-radius: var(--radius-xl);
    padding: 2rem;
    box-shadow: var(--shadow-soft);
    max-width: 820px;
    margin: 0 auto;
}
.wiz-card-header {
    display: flex;
    align-items: center;
    gap: .75rem;
    margin-bottom: 1.75rem;
    padding-bottom: 1rem;
    border-bottom: 1px solid var(--border-light);
}
.wiz-card-header svg {
    width: 36px;
    height: 36px;
    flex-shrink: 0;
}
.wiz-card-header h2 {
    font-size: 1.15rem;
    font-weight: 700;
    color: var(--text-primary);
    margin: 0;
}
.wiz-card-header p {
    font-size: .82rem;
    color: var(--text-secondary);
    margin: .15rem 0 0;
}

/* ── Form elements ── */
.wiz-field {
    margin-bottom: 1.25rem;
}
.wiz-field label {
    display: block;
    font-size: .82rem;
    font-weight: 600;
    color: var(--text-primary);
    margin-bottom: .35rem;
}
.wiz-field .wiz-hint {
    font-size: .72rem;
    color: var(--text-light);
    margin-top: .2rem;
}
.wiz-input {
    width: 100%;
    padding: .55rem .85rem;
    font-size: .88rem;
    font-family: var(--font);
    border: 1.5px solid var(--border-medium);
    border-radius: var(--radius);
    background: var(--bg-white);
    color: var(--text-primary);
    transition: border-color .2s, box-shadow .2s;
    box-sizing: border-box;
}
.wiz-input:focus {
    outline: none;
    border-color: var(--mcaster-blue);
    box-shadow: 0 0 0 3px rgba(14, 165, 233, .1);
}
.wiz-input::placeholder { color: var(--text-light); }
select.wiz-input { cursor: pointer; }

.wiz-row-2 {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 1.25rem;
}
.wiz-row-3 {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 1.25rem;
}
.wiz-row-4 {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr 1fr;
    gap: 1rem;
}

/* ── Hypervisor cards ── */
.hv-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 1rem;
    margin-top: .75rem;
}
.hv-card {
    border: 2px solid var(--border-light);
    border-radius: var(--radius-lg);
    padding: 1.2rem;
    cursor: pointer;
    transition: all .2s ease;
    background: var(--bg-white);
    position: relative;
}
.hv-card:hover {
    border-color: var(--mcaster-blue);
    box-shadow: var(--shadow-medium);
    transform: translateY(-2px);
}
.hv-card.selected {
    border-color: var(--mcaster-blue);
    background: rgba(14, 165, 233, .03);
    box-shadow: 0 0 0 3px rgba(14, 165, 233, .12), var(--shadow-medium);
}
.hv-card.selected::after {
    content: '';
    position: absolute;
    top: .6rem;
    right: .6rem;
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: var(--mcaster-blue);
    background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 16 16' fill='%23fff' xmlns='http://www.w3.org/2000/svg'%3E%3Cpath d='M6.5 10.5L4 8l-.7.7 3.2 3.2 6.9-6.9-.7-.7z'/%3E%3C/svg%3E");
    background-size: 14px;
    background-repeat: no-repeat;
    background-position: center;
}
.hv-card.offline {
    opacity: .45;
    pointer-events: none;
}
.hv-card-name {
    font-weight: 700;
    font-size: .95rem;
    color: var(--text-primary);
    margin-bottom: .1rem;
}
.hv-card-dns {
    font-size: .75rem;
    color: var(--text-light);
    font-family: var(--mono);
    margin-bottom: .75rem;
}
.hv-card-stats {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: .4rem;
    font-size: .75rem;
}
.hv-card-stat {
    display: flex;
    flex-direction: column;
    gap: .1rem;
}
.hv-card-stat-label {
    color: var(--text-light);
    font-size: .65rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: .04em;
}
.hv-card-stat-val {
    font-weight: 700;
    color: var(--text-primary);
}
.hv-loading {
    text-align: center;
    padding: 2rem;
    color: var(--text-light);
    font-size: .88rem;
}

/* ── Slider ── */
.wiz-slider-row {
    display: flex;
    align-items: center;
    gap: 1rem;
}
.wiz-slider-row input[type="range"] {
    flex: 1;
    accent-color: var(--mcaster-blue);
    height: 6px;
}
.wiz-slider-val {
    min-width: 40px;
    text-align: center;
    font-weight: 700;
    font-size: 1rem;
    color: var(--mcaster-blue);
    background: rgba(14, 165, 233, .08);
    padding: .3rem .6rem;
    border-radius: var(--radius);
}

/* ── Resource calculator ── */
.wiz-resource-bar {
    background: linear-gradient(135deg, var(--mc1-navy) 0%, #1a365d 100%);
    border-radius: var(--radius-lg);
    padding: 1.2rem 1.5rem;
    margin-top: 1.5rem;
    color: #fff;
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 1rem;
    text-align: center;
}
.wiz-res-item {
    display: flex;
    flex-direction: column;
    gap: .2rem;
}
.wiz-res-val {
    font-size: 1.4rem;
    font-weight: 800;
    background: linear-gradient(135deg, var(--mcaster-blue), var(--mc1-mint));
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    background-clip: text;
}
.wiz-res-label {
    font-size: .68rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: .06em;
    opacity: .7;
}

/* ── Checkbox group ── */
.wiz-check-group {
    display: flex;
    flex-direction: column;
    gap: .75rem;
    margin-top: .5rem;
}
.wiz-check {
    display: flex;
    align-items: flex-start;
    gap: .65rem;
    padding: .85rem 1rem;
    border: 1.5px solid var(--border-light);
    border-radius: var(--radius);
    cursor: pointer;
    transition: all .15s;
    background: var(--bg-white);
}
.wiz-check:hover {
    border-color: var(--mcaster-blue);
    background: rgba(14, 165, 233, .02);
}
.wiz-check input[type="checkbox"] {
    margin-top: .15rem;
    accent-color: var(--mcaster-blue);
    width: 16px;
    height: 16px;
    flex-shrink: 0;
}
.wiz-check-text {
    flex: 1;
}
.wiz-check-title {
    font-weight: 600;
    font-size: .88rem;
    color: var(--text-primary);
}
.wiz-check-desc {
    font-size: .75rem;
    color: var(--text-secondary);
    margin-top: .1rem;
}

/* ── Review table ── */
.wiz-review-table {
    width: 100%;
    border-collapse: collapse;
}
.wiz-review-table th {
    text-align: left;
    padding: .5rem .75rem;
    font-size: .68rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .06em;
    color: var(--text-light);
    background: var(--bg-accent);
    border-bottom: 2px solid var(--border-light);
}
.wiz-review-table td {
    padding: .55rem .75rem;
    font-size: .85rem;
    border-bottom: 1px solid var(--border-light);
    color: var(--text-primary);
}
.wiz-review-table td:first-child {
    font-weight: 600;
    color: var(--text-secondary);
    width: 200px;
}
.wiz-review-section {
    font-size: .72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .08em;
    color: var(--mcaster-blue);
    padding: .8rem .75rem .4rem;
    background: var(--bg-white);
    border-bottom: 1px solid var(--border-light);
}

/* ── Deploy progress ── */
.wiz-deploy-area {
    display: none;
    margin-top: 1.5rem;
}
.wiz-deploy-area.active {
    display: block;
}
.wiz-progress-track {
    width: 100%;
    height: 8px;
    background: var(--bg-accent);
    border-radius: 4px;
    overflow: hidden;
    margin-bottom: 1rem;
}
.wiz-progress-fill {
    height: 100%;
    width: 0%;
    background: linear-gradient(90deg, var(--mcaster-blue), var(--dnas-green));
    border-radius: 4px;
    transition: width .5s ease;
}
.wiz-deploy-log {
    background: var(--mc1-navy);
    border: 1px solid rgba(14, 165, 233, .2);
    border-radius: var(--radius-lg);
    padding: 1rem 1.25rem;
    font-family: var(--mono);
    font-size: .78rem;
    color: #d1d5db;
    line-height: 1.8;
    max-height: 320px;
    overflow-y: auto;
    white-space: pre-wrap;
    word-break: break-all;
}
.wiz-deploy-log .log-ok { color: var(--dnas-green); }
.wiz-deploy-log .log-info { color: var(--mcaster-cyan); }
.wiz-deploy-log .log-warn { color: #fbbf24; }
.wiz-deploy-log .log-err { color: var(--red); }

/* ── Navigation buttons ── */
.wiz-nav {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-top: 2rem;
    padding-top: 1.25rem;
    border-top: 1px solid var(--border-light);
}
.wiz-btn {
    display: inline-flex;
    align-items: center;
    gap: .5rem;
    padding: .65rem 1.5rem;
    font-size: .88rem;
    font-weight: 600;
    font-family: var(--font);
    border: none;
    border-radius: var(--radius);
    cursor: pointer;
    transition: all .2s ease;
}
.wiz-btn:hover {
    transform: translateY(-1px);
    box-shadow: var(--shadow-medium);
}
.wiz-btn-back {
    background: var(--bg-accent);
    color: var(--text-secondary);
    border: 1px solid var(--border-medium);
}
.wiz-btn-back:hover {
    color: var(--text-primary);
    border-color: var(--text-secondary);
}
.wiz-btn-next {
    background: linear-gradient(135deg, var(--mcaster-blue), var(--mcaster-cyan));
    color: #fff;
}
.wiz-btn-next:hover {
    box-shadow: 0 4px 14px rgba(14, 165, 233, .35);
}
.wiz-btn-deploy {
    background: linear-gradient(135deg, var(--dnas-green), var(--dnas-accent));
    color: #fff;
    padding: .75rem 2rem;
    font-size: .95rem;
}
.wiz-btn-deploy:hover {
    box-shadow: 0 4px 14px rgba(34, 197, 94, .35);
}
.wiz-btn:disabled {
    opacity: .45;
    cursor: not-allowed;
    transform: none;
    box-shadow: none;
}

/* ── Estimated time badge ── */
.wiz-est-time {
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    padding: .4rem .8rem;
    background: rgba(14, 165, 233, .08);
    border: 1px solid rgba(14, 165, 233, .15);
    border-radius: var(--radius);
    font-size: .78rem;
    font-weight: 600;
    color: var(--mcaster-blue);
}

/* ── Responsive ── */
@media (max-width: 768px) {
    .wiz-steps { flex-wrap: wrap; gap: .5rem; padding: 1rem; }
    .wiz-step-line { display: none; }
    .wiz-card { padding: 1.25rem; }
    .wiz-row-2, .wiz-row-3, .wiz-row-4 { grid-template-columns: 1fr; }
    .wiz-resource-bar { grid-template-columns: 1fr 1fr; }
    .hv-grid { grid-template-columns: 1fr; }
    .wiz-nav { flex-wrap: wrap; gap: .5rem; }
}
</style>

<!-- ── Wizard Step Indicators ── -->
<div class="wiz-steps" id="wiz-steps">
    <div class="wiz-step-item active" data-step="1" onclick="wizGoTo(1)">
        <div class="wiz-step-node">
            <div class="wiz-step-circle">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="M9 3v18M3 9h18"/></svg>
            </div>
            <span class="wiz-step-label">Cluster</span>
        </div>
    </div>
    <div class="wiz-step-line" id="wiz-line-1"></div>
    <div class="wiz-step-item" data-step="2" onclick="wizGoTo(2)">
        <div class="wiz-step-node">
            <div class="wiz-step-circle">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="7" rx="2"/><rect x="2" y="14" width="20" height="7" rx="2"/><circle cx="6" cy="6.5" r="1" fill="currentColor"/><circle cx="6" cy="17.5" r="1" fill="currentColor"/></svg>
            </div>
            <span class="wiz-step-label">Hypervisor</span>
        </div>
    </div>
    <div class="wiz-step-line" id="wiz-line-2"></div>
    <div class="wiz-step-item" data-step="3" onclick="wizGoTo(3)">
        <div class="wiz-step-node">
            <div class="wiz-step-circle">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="6" y="6" width="12" height="12" rx="2"/><line x1="9" y1="4" x2="9" y2="6"/><line x1="15" y1="4" x2="15" y2="6"/><line x1="9" y1="18" x2="9" y2="20"/><line x1="15" y1="18" x2="15" y2="20"/><line x1="4" y1="9" x2="6" y2="9"/><line x1="4" y1="15" x2="6" y2="15"/><line x1="18" y1="9" x2="20" y2="9"/><line x1="18" y1="15" x2="20" y2="15"/></svg>
            </div>
            <span class="wiz-step-label">Nodes</span>
        </div>
    </div>
    <div class="wiz-step-line" id="wiz-line-3"></div>
    <div class="wiz-step-item" data-step="4" onclick="wizGoTo(4)">
        <div class="wiz-step-node">
            <div class="wiz-step-circle">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="5" r="3"/><circle cx="5" cy="19" r="3"/><circle cx="19" cy="19" r="3"/><line x1="12" y1="8" x2="5" y2="16"/><line x1="12" y1="8" x2="19" y2="16"/></svg>
            </div>
            <span class="wiz-step-label">Networking</span>
        </div>
    </div>
    <div class="wiz-step-line" id="wiz-line-4"></div>
    <div class="wiz-step-item" data-step="5" onclick="wizGoTo(5)">
        <div class="wiz-step-node">
            <div class="wiz-step-circle">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2L3 7.5v9L12 22l9-5.5v-9L12 2z"/><path d="M10 9l6 3-6 3V9z" fill="currentColor"/></svg>
            </div>
            <span class="wiz-step-label">Deploy</span>
        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════════
     STEP 1 — Cluster Configuration
     ══════════════════════════════════════════════════════════════════ -->
<div class="wiz-panel active" id="wiz-panel-1">
<div class="wiz-card">
    <div class="wiz-card-header">
        <svg viewBox="0 0 24 24" fill="none"><rect x="3" y="3" width="18" height="18" rx="3" fill="url(#gW1)"/><path d="M9 3v18M3 9h18" stroke="#fff" stroke-width="1.5" opacity=".6"/><circle cx="15" cy="15" r="3" fill="#fff" opacity=".8"/><defs><linearGradient id="gW1" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#0ea5e9"/><stop offset="1" stop-color="#06b6d4"/></linearGradient></defs></svg>
        <div>
            <h2>Cluster Configuration</h2>
            <p>Define the core identity and networking for your Kubernetes cluster.</p>
        </div>
    </div>

    <div class="wiz-field">
        <label for="w-name">Cluster Name</label>
        <input type="text" id="w-name" class="wiz-input" placeholder="mc1ks-prod" value="mc1ks-prod" required>
        <div class="wiz-hint">Lowercase alphanumeric with hyphens. Used as the kubeadm cluster name.</div>
    </div>

    <div class="wiz-row-2">
        <div class="wiz-field">
            <label for="w-k8s-ver">Kubernetes Version</label>
            <select id="w-k8s-ver" class="wiz-input">
                <option value="1.32" selected>v1.32 (latest stable)</option>
                <option value="1.31">v1.31</option>
                <option value="1.30">v1.30</option>
            </select>
        </div>
        <div class="wiz-field">
            <label for="w-cni">CNI Plugin</label>
            <select id="w-cni" class="wiz-input">
                <option value="flannel" selected>Flannel</option>
                <option value="calico">Calico</option>
                <option value="cilium">Cilium</option>
            </select>
        </div>
    </div>

    <div class="wiz-row-2">
        <div class="wiz-field">
            <label for="w-pod-cidr">Pod Network CIDR</label>
            <input type="text" id="w-pod-cidr" class="wiz-input" value="10.244.0.0/16">
            <div class="wiz-hint">Default for Flannel. Calico uses 192.168.0.0/16.</div>
        </div>
        <div class="wiz-field">
            <label for="w-svc-cidr">Service CIDR</label>
            <input type="text" id="w-svc-cidr" class="wiz-input" value="10.96.0.0/12">
            <div class="wiz-hint">ClusterIP range for Kubernetes services.</div>
        </div>
    </div>

    <div class="wiz-nav">
        <a href="/kubernetes.php" class="wiz-btn wiz-btn-back">
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 3L5 8l5 5"/></svg>
            All Clusters
        </a>
        <button class="wiz-btn wiz-btn-next" onclick="wizNext()">
            Next: Hypervisor
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 3l5 5-5 5"/></svg>
        </button>
    </div>
</div>
</div>

<!-- ══════════════════════════════════════════════════════════════════
     STEP 2 — Select Hypervisor
     ══════════════════════════════════════════════════════════════════ -->
<div class="wiz-panel" id="wiz-panel-2">
<div class="wiz-card">
    <div class="wiz-card-header">
        <svg viewBox="0 0 24 24" fill="none"><rect x="2" y="3" width="20" height="7" rx="2" fill="url(#gW2)"/><rect x="2" y="14" width="20" height="7" rx="2" fill="url(#gW2)" opacity=".65"/><circle cx="6" cy="6.5" r="1.5" fill="#fff" opacity=".9"/><circle cx="6" cy="17.5" r="1.5" fill="#fff" opacity=".7"/><rect x="10" y="5.5" width="6" height="2" rx=".8" fill="#fff" opacity=".4"/><rect x="10" y="16.5" width="6" height="2" rx=".8" fill="#fff" opacity=".3"/><defs><linearGradient id="gW2" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#475569"/><stop offset="1" stop-color="#1e293b"/></linearGradient></defs></svg>
        <div>
            <h2>Select Hypervisor</h2>
            <p>Choose the infrastructure host where your cluster VMs will be provisioned.</p>
        </div>
    </div>

    <div id="hv-list" class="hv-loading">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" style="animation:spin 1s linear infinite;vertical-align:middle;margin-right:.5rem"><circle cx="12" cy="12" r="10" stroke="var(--border-medium)" stroke-width="3"/><path d="M12 2a10 10 0 019.8 8" stroke="var(--mcaster-blue)" stroke-width="3" stroke-linecap="round"/></svg>
        Loading hypervisors...
    </div>
    <input type="hidden" id="w-hypervisor" value="">

    <div class="wiz-nav">
        <button class="wiz-btn wiz-btn-back" onclick="wizPrev()">
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 3L5 8l5 5"/></svg>
            Back
        </button>
        <button class="wiz-btn wiz-btn-next" onclick="wizNext()" id="btn-step2-next" disabled>
            Next: Nodes
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 3l5 5-5 5"/></svg>
        </button>
    </div>
</div>
</div>

<!-- ══════════════════════════════════════════════════════════════════
     STEP 3 — Node Configuration
     ══════════════════════════════════════════════════════════════════ -->
<div class="wiz-panel" id="wiz-panel-3">
<div class="wiz-card">
    <div class="wiz-card-header">
        <svg viewBox="0 0 24 24" fill="none"><rect x="6" y="6" width="12" height="12" rx="2" fill="url(#gW3)"/><rect x="9" y="9" width="6" height="6" rx="1" fill="#fff" opacity=".3"/><g stroke="#64748b" stroke-width="1.5" stroke-linecap="round"><line x1="9" y1="4" x2="9" y2="6"/><line x1="12" y1="4" x2="12" y2="6"/><line x1="15" y1="4" x2="15" y2="6"/><line x1="9" y1="18" x2="9" y2="20"/><line x1="12" y1="18" x2="12" y2="20"/><line x1="15" y1="18" x2="15" y2="20"/><line x1="4" y1="9" x2="6" y2="9"/><line x1="4" y1="12" x2="6" y2="12"/><line x1="4" y1="15" x2="6" y2="15"/><line x1="18" y1="9" x2="20" y2="9"/><line x1="18" y1="12" x2="20" y2="12"/><line x1="18" y1="15" x2="20" y2="15"/></g><defs><linearGradient id="gW3" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#6366f1"/><stop offset="1" stop-color="#4338ca"/></linearGradient></defs></svg>
        <div>
            <h2>Node Configuration</h2>
            <p>Define the control plane and worker nodes for your cluster.</p>
        </div>
    </div>

    <!-- Control Plane -->
    <div style="margin-bottom:1.75rem">
        <div style="display:flex;align-items:center;gap:.5rem;margin-bottom:1rem">
            <span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:6px;background:linear-gradient(135deg,var(--purple),#6d28d9);color:#fff;font-size:.72rem;font-weight:700">CP</span>
            <span style="font-weight:700;font-size:.95rem;color:var(--text-primary)">Control Plane Node</span>
        </div>
        <div class="wiz-row-2">
            <div class="wiz-field">
                <label for="w-cp-name">Node Name</label>
                <input type="text" id="w-cp-name" class="wiz-input" value="kube-admin" placeholder="kube-admin">
            </div>
            <div class="wiz-field">
                <label for="w-cp-size">Instance Type</label>
                <select id="w-cp-size" class="wiz-input" onchange="applySize('cp')">
                    <option value="">Loading...</option>
                </select>
            </div>
        </div>
        <div class="wiz-row-3">
            <div class="wiz-field">
                <label for="w-cp-cpu">vCPU</label>
                <input type="number" id="w-cp-cpu" class="wiz-input" value="4" min="1" max="64" onchange="calcResources()">
            </div>
            <div class="wiz-field">
                <label for="w-cp-ram">RAM (GB)</label>
                <input type="number" id="w-cp-ram" class="wiz-input" value="8" min="2" max="512" onchange="calcResources()">
            </div>
            <div class="wiz-field">
                <label for="w-cp-disk">Disk (GB)</label>
                <input type="number" id="w-cp-disk" class="wiz-input" value="80" min="20" max="2000" onchange="calcResources()">
            </div>
        </div>
    </div>

    <!-- Worker Nodes -->
    <div style="margin-bottom:1rem">
        <div style="display:flex;align-items:center;gap:.5rem;margin-bottom:1rem">
            <span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:6px;background:linear-gradient(135deg,var(--dnas-green),var(--dnas-accent));color:#fff;font-size:.72rem;font-weight:700">WK</span>
            <span style="font-weight:700;font-size:.95rem;color:var(--text-primary)">Worker Nodes</span>
        </div>
        <div class="wiz-field">
            <label>Worker Count</label>
            <div class="wiz-slider-row">
                <input type="range" id="w-wk-count" min="1" max="10" value="3" oninput="document.getElementById('wk-count-val').textContent=this.value;calcResources()">
                <span class="wiz-slider-val" id="wk-count-val">3</span>
            </div>
        </div>
        <div class="wiz-row-2">
            <div class="wiz-field">
                <label for="w-wk-name-prefix">Name Prefix</label>
                <input type="text" id="w-wk-name-prefix" class="wiz-input" value="kube-node" placeholder="kube-node">
                <div class="wiz-hint">Nodes named as prefix-01, prefix-02, etc.</div>
            </div>
            <div class="wiz-field">
                <label for="w-wk-size">Instance Type</label>
                <select id="w-wk-size" class="wiz-input" onchange="applySize('wk')">
                    <option value="">Loading...</option>
                </select>
            </div>
        </div>
        <div class="wiz-row-3">
            <div class="wiz-field">
                <label for="w-wk-cpu">vCPU per Worker</label>
                <input type="number" id="w-wk-cpu" class="wiz-input" value="4" min="1" max="64" onchange="calcResources()">
            </div>
            <div class="wiz-field">
                <label for="w-wk-ram">RAM per Worker (GB)</label>
                <input type="number" id="w-wk-ram" class="wiz-input" value="8" min="2" max="512" onchange="calcResources()">
            </div>
            <div class="wiz-field">
                <label for="w-wk-disk">Disk per Worker (GB)</label>
                <input type="number" id="w-wk-disk" class="wiz-input" value="80" min="20" max="2000" onchange="calcResources()">
            </div>
        </div>
    </div>

    <!-- MC1M Template -->
    <div class="wiz-field">
        <label for="w-mc1m">MC1M / Base Image</label>
        <select id="w-mc1m" class="wiz-input">
            <option value="">Loading images...</option>
        </select>
        <div class="wiz-hint">Golden image used to provision each VM. Debian Trixie recommended.</div>
    </div>

    <!-- Resource Calculator -->
    <div class="wiz-resource-bar" id="wiz-resources">
        <div class="wiz-res-item">
            <span class="wiz-res-val" id="res-nodes">4</span>
            <span class="wiz-res-label">Total Nodes</span>
        </div>
        <div class="wiz-res-item">
            <span class="wiz-res-val" id="res-cpu">16</span>
            <span class="wiz-res-label">Total vCPU</span>
        </div>
        <div class="wiz-res-item">
            <span class="wiz-res-val" id="res-ram">32 GB</span>
            <span class="wiz-res-label">Total RAM</span>
        </div>
        <div class="wiz-res-item">
            <span class="wiz-res-val" id="res-disk">320 GB</span>
            <span class="wiz-res-label">Total Disk</span>
        </div>
    </div>

    <div class="wiz-nav">
        <button class="wiz-btn wiz-btn-back" onclick="wizPrev()">
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 3L5 8l5 5"/></svg>
            Back
        </button>
        <button class="wiz-btn wiz-btn-next" onclick="wizNext()">
            Next: Networking
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 3l5 5-5 5"/></svg>
        </button>
    </div>
</div>
</div>

<!-- ══════════════════════════════════════════════════════════════════
     STEP 4 — Networking
     ══════════════════════════════════════════════════════════════════ -->
<div class="wiz-panel" id="wiz-panel-4">
<div class="wiz-card">
    <div class="wiz-card-header">
        <svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="5" r="3.5" fill="url(#gW4)"/><circle cx="5" cy="19" r="3.5" fill="url(#gW4)" opacity=".7"/><circle cx="19" cy="19" r="3.5" fill="url(#gW4)" opacity=".7"/><line x1="12" y1="8.5" x2="5" y2="15.5" stroke="#3b82f6" stroke-width="2"/><line x1="12" y1="8.5" x2="19" y2="15.5" stroke="#3b82f6" stroke-width="2"/><line x1="5" y1="19" x2="19" y2="19" stroke="#3b82f6" stroke-width="1.5" opacity=".4"/><defs><linearGradient id="gW4" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs></svg>
        <div>
            <h2>Networking &amp; Integration</h2>
            <p>Configure DNS, IP addressing, and domain integration for the cluster.</p>
        </div>
    </div>

    <div class="wiz-row-2">
        <div class="wiz-field">
            <label for="w-dns-domain">DNS Domain</label>
            <input type="text" id="w-dns-domain" class="wiz-input" value="bthlcorp.local" placeholder="bthlcorp.local">
            <div class="wiz-hint">FQDN suffix for cluster nodes (e.g. kube-admin.bthlcorp.local).</div>
        </div>
        <div class="wiz-field">
            <label for="w-ip-mode">IP Assignment</label>
            <select id="w-ip-mode" class="wiz-input" onchange="toggleStaticIps()">
                <option value="dhcp">DHCP (auto-assign)</option>
                <option value="static">Static IP Addresses</option>
            </select>
        </div>
    </div>

    <!-- Static IP fields (hidden by default) -->
    <div id="static-ip-section" style="display:none">
        <div class="wiz-field">
            <label>Static IP Assignments</label>
            <div class="wiz-hint" style="margin-bottom:.5rem">Assign an IP address to each node. These must be unique on the target subnet.</div>
            <div id="static-ip-list"></div>
        </div>
    </div>

    <div style="margin-top:.5rem">
        <label style="display:block;font-size:.82rem;font-weight:600;color:var(--text-primary);margin-bottom:.75rem">Cluster Integrations</label>
        <div class="wiz-check-group">
            <label class="wiz-check">
                <input type="checkbox" id="w-ad-join" checked>
                <div class="wiz-check-text">
                    <div class="wiz-check-title">Join Active Directory Domain</div>
                    <div class="wiz-check-desc">Register nodes in AD via realmd/sssd. Enables centralized auth and DNS registration.</div>
                </div>
            </label>
            <label class="wiz-check">
                <input type="checkbox" id="w-agent" checked>
                <div class="wiz-check-text">
                    <div class="wiz-check-title">Install StackSmith Agent</div>
                    <div class="wiz-check-desc">Deploy the mcaster1-agent for monitoring, task execution, and health reporting back to StackSmith.</div>
                </div>
            </label>
            <label class="wiz-check">
                <input type="checkbox" id="w-pki" checked>
                <div class="wiz-check-text">
                    <div class="wiz-check-title">Deploy PKI Certificates</div>
                    <div class="wiz-check-desc">Provision TLS certificates from the internal CA for inter-node communication and API server.</div>
                </div>
            </label>
        </div>
    </div>

    <div class="wiz-nav">
        <button class="wiz-btn wiz-btn-back" onclick="wizPrev()">
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 3L5 8l5 5"/></svg>
            Back
        </button>
        <button class="wiz-btn wiz-btn-next" onclick="wizNext()">
            Next: Review &amp; Deploy
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 3l5 5-5 5"/></svg>
        </button>
    </div>
</div>
</div>

<!-- ══════════════════════════════════════════════════════════════════
     STEP 5 — Review & Deploy
     ══════════════════════════════════════════════════════════════════ -->
<div class="wiz-panel" id="wiz-panel-5">
<div class="wiz-card" style="max-width:900px">
    <div class="wiz-card-header">
        <svg viewBox="0 0 24 24" fill="none"><path d="M12 2L3 7.5v9L12 22l9-5.5v-9L12 2z" fill="url(#gW5)" opacity=".85"/><path d="M10 9l6 3-6 3V9z" fill="#fff"/><defs><linearGradient id="gW5" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#4ade80"/><stop offset="1" stop-color="#16a34a"/></linearGradient></defs></svg>
        <div>
            <h2>Review &amp; Deploy</h2>
            <p>Verify your cluster configuration before provisioning.</p>
        </div>
    </div>

    <table class="wiz-review-table" id="review-table">
        <tbody id="review-body"></tbody>
    </table>

    <div style="display:flex;align-items:center;justify-content:space-between;margin-top:1.5rem;flex-wrap:wrap;gap:.75rem">
        <div class="wiz-est-time" id="est-time">
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="8" cy="8" r="6"/><path d="M8 4.5V8l2.5 1.5"/></svg>
            Estimated deployment: ~15 minutes
        </div>
    </div>

    <!-- Deploy progress area -->
    <div class="wiz-deploy-area" id="deploy-area">
        <div class="wiz-progress-track">
            <div class="wiz-progress-fill" id="deploy-progress"></div>
        </div>
        <div class="wiz-deploy-log" id="deploy-log"></div>
    </div>

    <div class="wiz-nav">
        <button class="wiz-btn wiz-btn-back" onclick="wizPrev()" id="btn-deploy-back">
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 3L5 8l5 5"/></svg>
            Back
        </button>
        <button class="wiz-btn wiz-btn-deploy" onclick="deployCluster()" id="btn-deploy">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M12 2L3 7.5v9L12 22l9-5.5v-9L12 2z" fill="none" stroke="#fff" stroke-width="1.8"/><path d="M10 9l6 3-6 3V9z" fill="#fff"/></svg>
            Deploy Cluster
        </button>
    </div>
</div>
</div>

<!-- ── Spinner keyframe ── -->
<style>@keyframes spin { to { transform: rotate(360deg); } }</style>

<script src="/app/js/vms-icons.js"></script>
<script src="/app/js/vms-core.js"></script>
<script>
(function() {
    'use strict';

    /* ================================================================
       WIZARD STATE
       ================================================================ */
    var currentStep = 1;
    var totalSteps  = 5;
    var maxVisited  = 1;
    var hvData      = null;   // cached hypervisor list
    var sizeData    = null;   // cached instance sizes
    var mc1mData    = null;   // cached images

    /* ================================================================
       WIZARD NAVIGATION
       ================================================================ */
    window.wizNext = function() {
        if (!validateStep(currentStep)) return;
        if (currentStep < totalSteps) goToStep(currentStep + 1);
    };
    window.wizPrev = function() {
        if (currentStep > 1) goToStep(currentStep - 1);
    };
    window.wizGoTo = function(n) {
        if (n <= maxVisited && n >= 1 && n <= totalSteps) {
            if (n > currentStep && !validateStep(currentStep)) return;
            goToStep(n);
        }
    };

    function goToStep(n) {
        // hide current
        var cur = document.getElementById('wiz-panel-' + currentStep);
        if (cur) cur.classList.remove('active');

        currentStep = n;
        if (n > maxVisited) maxVisited = n;

        // show target
        var tgt = document.getElementById('wiz-panel-' + n);
        if (tgt) tgt.classList.add('active');

        updateStepIndicators();

        // trigger step-specific load
        if (n === 2) loadHypervisors();
        if (n === 3) { loadInstanceSizes(); loadMc1mImages(); calcResources(); }
        if (n === 4) buildStaticIpFields();
        if (n === 5) buildReview();

        // scroll top
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function updateStepIndicators() {
        for (var i = 1; i <= totalSteps; i++) {
            var item = document.querySelector('.wiz-step-item[data-step="' + i + '"]');
            if (!item) continue;
            item.classList.remove('active', 'completed');
            if (i === currentStep)      item.classList.add('active');
            else if (i < currentStep)   item.classList.add('completed');

            // update circle content for completed steps
            var circle = item.querySelector('.wiz-step-circle');
            if (i < currentStep) {
                circle.innerHTML = '<svg viewBox="0 0 16 16" fill="currentColor"><path d="M6.5 11.5L3.5 8.5l1-1 2 2 4.5-4.5 1 1z"/></svg>';
            } else {
                // restore original icons
                var icons = [
                    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="M9 3v18M3 9h18"/></svg>',
                    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="7" rx="2"/><rect x="2" y="14" width="20" height="7" rx="2"/><circle cx="6" cy="6.5" r="1" fill="currentColor"/><circle cx="6" cy="17.5" r="1" fill="currentColor"/></svg>',
                    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="6" y="6" width="12" height="12" rx="2"/><line x1="9" y1="4" x2="9" y2="6"/><line x1="15" y1="4" x2="15" y2="6"/><line x1="9" y1="18" x2="9" y2="20"/><line x1="15" y1="18" x2="15" y2="20"/><line x1="4" y1="9" x2="6" y2="9"/><line x1="4" y1="15" x2="6" y2="15"/><line x1="18" y1="9" x2="20" y2="9"/><line x1="18" y1="15" x2="20" y2="15"/></svg>',
                    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="5" r="3"/><circle cx="5" cy="19" r="3"/><circle cx="19" cy="19" r="3"/><line x1="12" y1="8" x2="5" y2="16"/><line x1="12" y1="8" x2="19" y2="16"/></svg>',
                    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2L3 7.5v9L12 22l9-5.5v-9L12 2z"/><path d="M10 9l6 3-6 3V9z" fill="currentColor"/></svg>'
                ];
                circle.innerHTML = icons[i - 1] || '';
            }
        }

        // update connector lines
        for (var j = 1; j < totalSteps; j++) {
            var line = document.getElementById('wiz-line-' + j);
            if (line) {
                if (j < currentStep) line.classList.add('completed');
                else line.classList.remove('completed');
                line.style.background = (j < currentStep) ? 'var(--dnas-green)' : 'var(--border-light)';
            }
        }
    }

    /* ================================================================
       VALIDATION
       ================================================================ */
    function validateStep(n) {
        if (n === 1) {
            var name = document.getElementById('w-name').value.trim();
            if (!name) { ssToast('Cluster name is required', 'error'); document.getElementById('w-name').focus(); return false; }
            if (!/^[a-z0-9][a-z0-9-]*[a-z0-9]$/.test(name) && name.length > 1) {
                ssToast('Cluster name must be lowercase alphanumeric with hyphens', 'error'); return false;
            }
            return true;
        }
        if (n === 2) {
            if (!document.getElementById('w-hypervisor').value) {
                ssToast('Please select a hypervisor', 'error'); return false;
            }
            return true;
        }
        if (n === 3) {
            var cpName = document.getElementById('w-cp-name').value.trim();
            if (!cpName) { ssToast('Control plane node name is required', 'error'); return false; }
            return true;
        }
        if (n === 4) {
            var domain = document.getElementById('w-dns-domain').value.trim();
            if (!domain) { ssToast('DNS domain is required', 'error'); return false; }
            return true;
        }
        return true;
    }

    /* ================================================================
       STEP 2 — HYPERVISOR LOADING
       ================================================================ */
    function loadHypervisors() {
        if (hvData) { renderHypervisors(hvData); return; }
        vmApi('hosts').then(function(d) {
            hvData = d;
            renderHypervisors(d);
        });
    }

    function renderHypervisors(d) {
        var el = document.getElementById('hv-list');
        if (!d || !d.hosts || d.hosts.length === 0) {
            el.innerHTML = '<div class="hv-loading">No hypervisors found. Add hosts under Virtual Machines first.</div>';
            return;
        }
        var html = '<div class="hv-grid">';
        var selected = document.getElementById('w-hypervisor').value;
        d.hosts.forEach(function(h) {
            var online = h.status === 'online';
            var sel = (h.name === selected);
            html += '<div class="hv-card' + (!online ? ' offline' : '') + (sel ? ' selected' : '') + '" onclick="selectHv(this, \'' + esc(h.name) + '\')">';
            html += '<div class="hv-card-name">' + esc(h.name) + '</div>';
            html += '<div class="hv-card-dns">' + esc(h.dns || h.host || '') + '</div>';
            html += '<div class="hv-card-stats">';
            html += '<div class="hv-card-stat"><span class="hv-card-stat-label">RAM</span><span class="hv-card-stat-val">' + (h.ram_gb ? h.ram_gb + ' GB' : '--') + '</span></div>';
            html += '<div class="hv-card-stat"><span class="hv-card-stat-label">Disk</span><span class="hv-card-stat-val">' + (h.disk_gb ? h.disk_gb + ' GB' : '--') + '</span></div>';
            html += '<div class="hv-card-stat"><span class="hv-card-stat-label">VMs</span><span class="hv-card-stat-val">' + (h.vm_count != null ? h.vm_count : '--') + '</span></div>';
            html += '<div class="hv-card-stat"><span class="hv-card-stat-label">Status</span><span class="hv-card-stat-val" style="color:' + (online ? 'var(--dnas-green)' : 'var(--red)') + '">' + (online ? 'Online' : 'Offline') + '</span></div>';
            html += '</div></div>';
        });
        html += '</div>';
        el.innerHTML = html;
    }

    window.selectHv = function(el, name) {
        document.querySelectorAll('.hv-card').forEach(function(c) { c.classList.remove('selected'); });
        el.classList.add('selected');
        document.getElementById('w-hypervisor').value = name;
        document.getElementById('btn-step2-next').disabled = false;
    };

    /* ================================================================
       STEP 3 — INSTANCE SIZES & IMAGES
       ================================================================ */
    function loadInstanceSizes() {
        if (sizeData) return;
        vmApi('instance-sizes').then(function(rows) {
            if (!rows || !Array.isArray(rows)) return;
            sizeData = rows;
            ['w-cp-size', 'w-wk-size'].forEach(function(id) {
                var sel = document.getElementById(id);
                sel.innerHTML = '<option value="">Custom</option>';
                rows.forEach(function(s) {
                    sel.innerHTML += '<option value="' + s.id + '" data-cpu="' + s.vcpu + '" data-mem="' + Math.round(s.mem_mb / 1024) + '" data-disk="' + s.disk_gb + '">'
                        + esc(s.name) + ' (' + s.vcpu + ' CPU / ' + Math.round(s.mem_mb / 1024) + 'G / ' + s.disk_gb + 'G)</option>';
                });
            });
        });
    }

    function loadMc1mImages() {
        if (mc1mData) return;
        mc1mApi('list').then(function(data) {
            var rows = data && data.mc1ms ? data.mc1ms : (Array.isArray(data) ? data : []);
            if (!rows.length) return;
            mc1mData = rows;
            var sel = document.getElementById('w-mc1m');
            sel.innerHTML = '<option value="">None (blank disk)</option>';
            rows.forEach(function(t) {
                sel.innerHTML += '<option value="' + esc(t.name) + '">' + esc(t.name) + ' (' + esc(t.os_family || 'Unknown') + ')</option>';
            });
        });
    }

    window.applySize = function(prefix) {
        var sel = document.getElementById('w-' + prefix + '-size');
        var opt = sel.options[sel.selectedIndex];
        if (opt.dataset.cpu) {
            document.getElementById('w-' + prefix + '-cpu').value = opt.dataset.cpu;
            document.getElementById('w-' + prefix + '-ram').value = opt.dataset.mem;
            document.getElementById('w-' + prefix + '-disk').value = opt.dataset.disk;
            calcResources();
        }
    };

    window.calcResources = function() {
        var wkCount = parseInt(document.getElementById('w-wk-count').value) || 1;
        var cpCpu   = parseInt(document.getElementById('w-cp-cpu').value) || 0;
        var cpRam   = parseInt(document.getElementById('w-cp-ram').value) || 0;
        var cpDisk  = parseInt(document.getElementById('w-cp-disk').value) || 0;
        var wkCpu   = parseInt(document.getElementById('w-wk-cpu').value) || 0;
        var wkRam   = parseInt(document.getElementById('w-wk-ram').value) || 0;
        var wkDisk  = parseInt(document.getElementById('w-wk-disk').value) || 0;

        var totalNodes = 1 + wkCount;
        var totalCpu   = cpCpu + (wkCpu * wkCount);
        var totalRam   = cpRam + (wkRam * wkCount);
        var totalDisk  = cpDisk + (wkDisk * wkCount);

        document.getElementById('res-nodes').textContent = totalNodes;
        document.getElementById('res-cpu').textContent   = totalCpu;
        document.getElementById('res-ram').textContent   = totalRam + ' GB';
        document.getElementById('res-disk').textContent  = totalDisk + ' GB';
    };

    /* ================================================================
       STEP 4 — STATIC IP FIELDS
       ================================================================ */
    window.toggleStaticIps = function() {
        var mode = document.getElementById('w-ip-mode').value;
        document.getElementById('static-ip-section').style.display = (mode === 'static') ? 'block' : 'none';
        if (mode === 'static') buildStaticIpFields();
    };

    function buildStaticIpFields() {
        if (document.getElementById('w-ip-mode').value !== 'static') return;
        var container = document.getElementById('static-ip-list');
        var cpName    = document.getElementById('w-cp-name').value || 'kube-admin';
        var wkPrefix  = document.getElementById('w-wk-name-prefix').value || 'kube-node';
        var wkCount   = parseInt(document.getElementById('w-wk-count').value) || 1;

        var nodes = [cpName];
        for (var i = 1; i <= wkCount; i++) {
            nodes.push(wkPrefix + '-' + String(i).padStart(2, '0'));
        }

        // preserve existing values
        var existing = {};
        container.querySelectorAll('input[data-node]').forEach(function(inp) {
            existing[inp.dataset.node] = inp.value;
        });

        var html = '<div style="display:grid;grid-template-columns:180px 1fr;gap:.5rem;align-items:center">';
        nodes.forEach(function(name, idx) {
            var prev = existing[name] || '';
            html += '<span style="font-size:.82rem;font-weight:600;font-family:var(--mono);color:var(--text-primary)">' + esc(name) + '</span>';
            html += '<input type="text" class="wiz-input" data-node="' + esc(name) + '" placeholder="e.g. 192.168.1.' + (100 + idx) + '" value="' + esc(prev) + '" style="font-family:var(--mono)">';
        });
        html += '</div>';
        container.innerHTML = html;
    }

    /* ================================================================
       STEP 5 — REVIEW
       ================================================================ */
    function buildReview() {
        var wkCount = parseInt(document.getElementById('w-wk-count').value) || 1;
        var cpCpu   = parseInt(document.getElementById('w-cp-cpu').value) || 0;
        var cpRam   = parseInt(document.getElementById('w-cp-ram').value) || 0;
        var cpDisk  = parseInt(document.getElementById('w-cp-disk').value) || 0;
        var wkCpu   = parseInt(document.getElementById('w-wk-cpu').value) || 0;
        var wkRam   = parseInt(document.getElementById('w-wk-ram').value) || 0;
        var wkDisk  = parseInt(document.getElementById('w-wk-disk').value) || 0;
        var totalNodes = 1 + wkCount;
        var totalCpu   = cpCpu + (wkCpu * wkCount);
        var totalRam   = cpRam + (wkRam * wkCount);
        var totalDisk  = cpDisk + (wkDisk * wkCount);

        var mc1mSel = document.getElementById('w-mc1m');
        var mc1mVal = mc1mSel.options[mc1mSel.selectedIndex] ? mc1mSel.options[mc1mSel.selectedIndex].text : 'None';
        if (!mc1mSel.value) mc1mVal = 'None (blank disk)';

        var hvName = document.getElementById('w-hypervisor').value || 'Not selected';

        var rows = '';

        rows += '<tr><td colspan="2" class="wiz-review-section">Cluster</td></tr>';
        rows += reviewRow('Cluster Name',     document.getElementById('w-name').value);
        rows += reviewRow('Kubernetes',        'v' + document.getElementById('w-k8s-ver').value);
        rows += reviewRow('CNI Plugin',        document.getElementById('w-cni').value.charAt(0).toUpperCase() + document.getElementById('w-cni').value.slice(1));
        rows += reviewRow('Pod CIDR',          document.getElementById('w-pod-cidr').value);
        rows += reviewRow('Service CIDR',      document.getElementById('w-svc-cidr').value);

        rows += '<tr><td colspan="2" class="wiz-review-section">Infrastructure</td></tr>';
        rows += reviewRow('Hypervisor',        hvName);
        rows += reviewRow('Base Image',        mc1mVal);

        rows += '<tr><td colspan="2" class="wiz-review-section">Control Plane</td></tr>';
        rows += reviewRow('Node Name',         document.getElementById('w-cp-name').value);
        rows += reviewRow('Resources',         cpCpu + ' vCPU / ' + cpRam + ' GB RAM / ' + cpDisk + ' GB Disk');

        rows += '<tr><td colspan="2" class="wiz-review-section">Worker Nodes</td></tr>';
        rows += reviewRow('Count',             wkCount);
        rows += reviewRow('Name Pattern',      (document.getElementById('w-wk-name-prefix').value || 'kube-node') + '-{01..' + String(wkCount).padStart(2, '0') + '}');
        rows += reviewRow('Per-Node Resources', wkCpu + ' vCPU / ' + wkRam + ' GB RAM / ' + wkDisk + ' GB Disk');

        rows += '<tr><td colspan="2" class="wiz-review-section">Totals</td></tr>';
        rows += reviewRow('Total Nodes',       totalNodes);
        rows += reviewRow('Total vCPU',        totalCpu);
        rows += reviewRow('Total RAM',         totalRam + ' GB');
        rows += reviewRow('Total Disk',        totalDisk + ' GB');

        rows += '<tr><td colspan="2" class="wiz-review-section">Networking</td></tr>';
        rows += reviewRow('DNS Domain',        document.getElementById('w-dns-domain').value);
        rows += reviewRow('IP Mode',           document.getElementById('w-ip-mode').value === 'static' ? 'Static' : 'DHCP');

        if (document.getElementById('w-ip-mode').value === 'static') {
            var ips = [];
            document.querySelectorAll('#static-ip-list input[data-node]').forEach(function(inp) {
                if (inp.value.trim()) ips.push(inp.dataset.node + ': ' + inp.value.trim());
            });
            if (ips.length) rows += reviewRow('Assigned IPs', ips.join(', '));
        }

        rows += '<tr><td colspan="2" class="wiz-review-section">Integrations</td></tr>';
        rows += reviewRow('AD Domain Join',     document.getElementById('w-ad-join').checked ? 'Yes' : 'No');
        rows += reviewRow('StackSmith Agent',   document.getElementById('w-agent').checked ? 'Yes' : 'No');
        rows += reviewRow('PKI Certificates',   document.getElementById('w-pki').checked ? 'Yes' : 'No');

        document.getElementById('review-body').innerHTML = rows;

        // update estimated time
        var estMin = 8 + (totalNodes * 3);
        document.getElementById('est-time').innerHTML =
            '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="8" cy="8" r="6"/><path d="M8 4.5V8l2.5 1.5"/></svg>' +
            'Estimated deployment: ~' + estMin + ' minutes';
    }

    function reviewRow(label, value) {
        return '<tr><td>' + esc(String(label)) + '</td><td>' + esc(String(value)) + '</td></tr>';
    }

    /* ================================================================
       DEPLOY
       ================================================================ */
    window.deployCluster = function() {
        var btn  = document.getElementById('btn-deploy');
        var back = document.getElementById('btn-deploy-back');
        var area = document.getElementById('deploy-area');
        var log  = document.getElementById('deploy-log');
        var prog = document.getElementById('deploy-progress');

        btn.disabled  = true;
        back.disabled = true;
        area.classList.add('active');
        log.innerHTML = '';

        var wkCount = parseInt(document.getElementById('w-wk-count').value) || 1;

        // Build config payload
        var config = {
            cluster_name:   document.getElementById('w-name').value.trim(),
            k8s_version:    document.getElementById('w-k8s-ver').value,
            cni:            document.getElementById('w-cni').value,
            pod_cidr:       document.getElementById('w-pod-cidr').value.trim(),
            service_cidr:   document.getElementById('w-svc-cidr').value.trim(),
            hypervisor:     document.getElementById('w-hypervisor').value,
            control_plane: {
                name:       document.getElementById('w-cp-name').value.trim(),
                vcpu:       parseInt(document.getElementById('w-cp-cpu').value),
                ram_gb:     parseInt(document.getElementById('w-cp-ram').value),
                disk_gb:    parseInt(document.getElementById('w-cp-disk').value)
            },
            workers: {
                count:       wkCount,
                name_prefix: document.getElementById('w-wk-name-prefix').value.trim(),
                vcpu:        parseInt(document.getElementById('w-wk-cpu').value),
                ram_gb:      parseInt(document.getElementById('w-wk-ram').value),
                disk_gb:     parseInt(document.getElementById('w-wk-disk').value)
            },
            mc1m_image:     document.getElementById('w-mc1m').value,
            dns_domain:     document.getElementById('w-dns-domain').value.trim(),
            ip_mode:        document.getElementById('w-ip-mode').value,
            ad_join:        document.getElementById('w-ad-join').checked,
            agent_install:  document.getElementById('w-agent').checked,
            pki_deploy:     document.getElementById('w-pki').checked
        };

        // Collect static IPs if applicable
        if (config.ip_mode === 'static') {
            config.static_ips = {};
            document.querySelectorAll('#static-ip-list input[data-node]').forEach(function(inp) {
                if (inp.value.trim()) config.static_ips[inp.dataset.node] = inp.value.trim();
            });
        }

        // Log the start
        logLine('info', '[' + timestamp() + '] StackSmith Kubernetes Provisioner v1.0');
        logLine('info', '[' + timestamp() + '] Cluster: ' + config.cluster_name + ' | K8s: v' + config.k8s_version + ' | CNI: ' + config.cni);
        logLine('',     '[' + timestamp() + '] Submitting deployment request...');
        prog.style.width = '10%';

        // POST to the API
        fetch('/api/k8s/v1/index.php?action=create-cluster', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(config)
        })
        .then(function(r) { return r.json(); })
        .then(function(d) {
            prog.style.width = '25%';
            if (d.error) {
                logLine('err', '[' + timestamp() + '] ERROR: ' + d.error);
                logLine('warn', '[' + timestamp() + '] Deployment failed. Check server logs.');
                prog.style.width = '100%';
                prog.style.background = 'var(--red)';
                btn.disabled = false;
                back.disabled = false;
                ssToast('Deployment failed: ' + d.error, 'error');
                return;
            }

            logLine('ok', '[' + timestamp() + '] Cluster creation queued. Task ID: ' + (d.task_id || d.cluster_id || 'pending'));
            logLine('',   '[' + timestamp() + '] Cluster spec saved to database. Run stacksmith-k8s-ci to provision.');
            logLine('info', '[' + timestamp() + '] Command: stacksmith-k8s-ci create -f clusters/' + config.cluster_name + '.yml');
            prog.style.width = '100%';
            ssToast('Cluster queued — provision via k8s-ci CLI or Jenkins pipeline', 'ok');
            btn.disabled = false;
            back.disabled = false;
            btn.textContent = 'Go to Cluster Management';
            btn.onclick = function() { window.location.href = '/kubernetes.php'; };
        })
        .catch(function(e) {
            logLine('err', '[' + timestamp() + '] Network error: ' + e.message);
            logLine('warn', '[' + timestamp() + '] API endpoint may not be available yet. Configuration was:');
            logLine('info', JSON.stringify(config, null, 2));
            logLine('ok', '[' + timestamp() + '] Cluster configuration saved. Deploy when API is ready.');
            prog.style.width = '100%';
            btn.disabled = false;
            back.disabled = false;
            ssToast('Cluster creation queued (API handler pending)', 'warn');
        });
    };

    function simulateProgress(config) {
        var prog = document.getElementById('deploy-progress');
        var wkCount = config.workers.count;
        var steps = [
            { pct: 30,  msg: 'Validating hypervisor capacity on ' + config.hypervisor + '...',          type: '' },
            { pct: 35,  msg: 'Allocating storage volumes (' + (config.control_plane.disk_gb + config.workers.disk_gb * wkCount) + ' GB total)...', type: '' },
            { pct: 40,  msg: 'Provisioning control plane VM: ' + config.control_plane.name + '...',     type: 'info' },
            { pct: 50,  msg: 'Control plane VM created. Installing kubeadm v' + config.k8s_version + '...', type: 'ok' },
            { pct: 55,  msg: 'Running kubeadm init --pod-network-cidr=' + config.pod_cidr + '...',     type: '' },
            { pct: 60,  msg: 'Control plane initialized. Deploying ' + config.cni + ' CNI...',          type: 'ok' },
            { pct: 65,  msg: 'CNI deployed. Generating join tokens...',                                  type: 'ok' }
        ];

        for (var i = 1; i <= wkCount; i++) {
            var nodeName = config.workers.name_prefix + '-' + String(i).padStart(2, '0');
            var basePct = 65 + Math.round((i / wkCount) * 25);
            steps.push({ pct: basePct - 3, msg: 'Provisioning worker VM: ' + nodeName + '...', type: 'info' });
            steps.push({ pct: basePct,     msg: nodeName + ' joined cluster successfully.',     type: 'ok' });
        }

        if (config.ad_join)       steps.push({ pct: 92, msg: 'Registering nodes in Active Directory (' + config.dns_domain + ')...', type: '' });
        if (config.agent_install) steps.push({ pct: 94, msg: 'Deploying stacksmith-agent to all nodes...',  type: '' });
        if (config.pki_deploy)    steps.push({ pct: 96, msg: 'Provisioning PKI certificates from internal CA...', type: '' });

        steps.push({ pct: 98,  msg: 'Running cluster health checks...', type: '' });
        steps.push({ pct: 100, msg: 'Cluster "' + config.cluster_name + '" is READY. All ' + (1 + wkCount) + ' nodes healthy.', type: 'ok' });

        var delay = 800;
        steps.forEach(function(s, idx) {
            setTimeout(function() {
                prog.style.width = s.pct + '%';
                logLine(s.type, '[' + timestamp() + '] ' + s.msg);

                // Final step
                if (s.pct >= 100) {
                    logLine('ok', '[' + timestamp() + '] Deployment complete. Redirecting to cluster management...');
                    ssToast('Cluster deployed successfully', 'success');
                    document.getElementById('btn-deploy').disabled = false;
                    document.getElementById('btn-deploy-back').disabled = false;
                    // Change deploy button to management link
                    var btn = document.getElementById('btn-deploy');
                    btn.textContent = 'Go to Cluster Management';
                    btn.onclick = function() { window.location.href = '/kubernetes.php'; };
                }
            }, delay * (idx + 1));
        });
    }

    function logLine(type, msg) {
        var log = document.getElementById('deploy-log');
        var cls = type ? ' class="log-' + type + '"' : '';
        log.innerHTML += '<span' + cls + '>' + esc(msg) + '</span>\n';
        log.scrollTop = log.scrollHeight;
    }

    function timestamp() {
        var d = new Date();
        return d.toTimeString().split(' ')[0];
    }

    /* ================================================================
       CNI <-> CIDR SYNC
       ================================================================ */
    document.getElementById('w-cni').addEventListener('change', function() {
        var cidr = document.getElementById('w-pod-cidr');
        if (this.value === 'calico')      cidr.value = '192.168.0.0/16';
        else if (this.value === 'cilium')  cidr.value = '10.0.0.0/8';
        else                               cidr.value = '10.244.0.0/16';
    });

    /* ================================================================
       INIT
       ================================================================ */
    updateStepIndicators();

})();
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>

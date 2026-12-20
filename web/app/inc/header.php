<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/traits.db.class.php';
require_once __DIR__ . '/auth.php';

$_seo_title = h(($page_title ?? 'Infrastructure Management') . ' — Mcaster1StackSmith');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title><?= $_seo_title ?></title>
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#0d2342">
<link rel="icon" href="/static/favicon.svg" type="image/svg+xml">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<style>
/* StackSmith — MediaCast One Corporate Theme
   Brand: Mcaster1 / BTHLCorp / CasterClub
   Derived from mediacast.one unified color system */

:root {
    --mcaster-blue: #0ea5e9;
    --primary: #0ea5e9;
    --mcaster-cyan: #06b6d4;
    --dnas-green: #22c55e;
    --dnas-accent: #16a34a;
    --professional-blue: #3b82f6;
    --navy-blue: #1e40af;
    --mc1-navy: #0d2342;
    --mc1-gold: #ffc42e;
    --mc1-mint: #1de9b6;
    --red: #ef4444;
    --purple: #8b5cf6;
    --pink: #ec4899;
    --text-primary: #1f2937;
    --text-secondary: #6b7280;
    --text-light: #9ca3af;
    --bg-white: #ffffff;
    --bg-light: #f8fafc;
    --bg-accent: #f1f5f9;
    --border-light: #e2e8f0;
    --border-medium: #cbd5e1;
    --shadow-soft: 0 1px 3px 0 rgb(0 0 0 / 0.1);
    --shadow-medium: 0 4px 6px -1px rgb(0 0 0 / 0.1);
    --shadow-large: 0 10px 15px -3px rgb(0 0 0 / 0.1);
    --gradient-brand: linear-gradient(135deg, var(--mcaster-blue), var(--dnas-green));
    --gradient-hero: linear-gradient(135deg, var(--mc1-navy) 0%, #1565c0 100%);
    --font: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
    --mono: 'JetBrains Mono', 'SF Mono', Monaco, monospace;
    --radius: 0.5rem;
    --radius-lg: 0.75rem;
    --radius-xl: 1rem;
    --transition: 0.2s ease;

    /* Header tier heights */
    --topbar-h: 48px;
    --servicebar-h: 40px;
    --breadcrumb-h: 36px;
    --header-total-h: calc(var(--topbar-h) + var(--servicebar-h) + var(--breadcrumb-h));

    /* Mega menu */
    --mega-bg: #ffffff;
    --mega-hover: #f0f9ff;
    --mega-shadow: 0 12px 40px -4px rgb(0 0 0 / 0.18), 0 4px 12px -2px rgb(0 0 0 / 0.08);
}

*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { scroll-behavior: smooth; }
body { font-family: var(--font); background: var(--bg-light); color: #111827; line-height: 1.6; -webkit-font-smoothing: antialiased; font-size: 14px; }
a { color: var(--mcaster-blue); text-decoration: none; transition: color var(--transition); }
a:hover { color: var(--dnas-green); }
code, pre { font-family: var(--mono); font-size: .85em; background: var(--bg-accent); padding: .1em .35em; border-radius: 4px; }
pre { padding: .8rem; overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: .85rem; }
th { text-align: left; padding: .6rem .8rem; background: var(--bg-accent); color: #374151; font-weight: 600; font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; border-bottom: 2px solid var(--border-light); }
td { padding: .55rem .8rem; border-bottom: 1px solid var(--border-light); }
tr:hover td { background: rgba(14,165,233,.03); }

/* ========================================
   TIER 1: TOP BAR
   ======================================== */
.mc1-topbar {
    position: sticky; top: 0; z-index: 200;
    background: var(--mc1-navy);
    height: var(--topbar-h);
    padding: 0 1rem;
    display: flex; align-items: center; justify-content: space-between;
    box-shadow: 0 2px 8px rgb(0 0 0 / 0.3);
}

/* Brand */
.mc1-topbar-brand { display: flex; align-items: center; gap: .55rem; text-decoration: none; flex-shrink: 0; }
.mc1-topbar-brand svg { flex-shrink: 0; }
.mc1-topbar-brand-text { display: flex; flex-direction: column; line-height: 1.15; }
.mc1-topbar-brand-name { color: #fff; font-weight: 800; font-size: .9rem; letter-spacing: -.01em; white-space: nowrap; }
.mc1-topbar-brand-sub { color: rgba(255,255,255,.45); font-size: .6rem; font-weight: 500; letter-spacing: .04em; white-space: nowrap; }

/* Search */
.mc1-topbar-search { flex: 0 1 340px; margin: 0 1.5rem; }
.mc1-topbar-search input {
    width: 100%; height: 30px;
    background: rgba(255,255,255,.1); border: 1px solid rgba(255,255,255,.12);
    border-radius: 15px; padding: 0 .8rem; color: #fff;
    font-family: var(--font); font-size: .78rem;
    outline: none; transition: all var(--transition);
}
.mc1-topbar-search input::placeholder { color: rgba(255,255,255,.4); }
.mc1-topbar-search input:focus { background: rgba(255,255,255,.15); border-color: var(--mcaster-cyan); box-shadow: 0 0 0 2px rgba(6,182,212,.15); }

/* Right controls */
.mc1-topbar-right { display: flex; align-items: center; gap: .6rem; flex-shrink: 0; }

/* Live clock */
.mc1-clock { display: flex; flex-direction: column; align-items: flex-end; line-height: 1.15; cursor: pointer; padding: 2px 6px; border-radius: 4px; transition: background var(--transition); }
.mc1-clock:hover { background: rgba(255,255,255,.08); }
.mc1-clock-12 { color: #fff; font-size: .72rem; font-weight: 600; font-variant-numeric: tabular-nums; }
.mc1-clock-24 { color: rgba(255,255,255,.5); font-size: .6rem; font-variant-numeric: tabular-nums; }
.mc1-clock-date { color: rgba(255,255,255,.35); font-size: .55rem; font-variant-numeric: tabular-nums; }

/* Icon buttons */
.mc1-topbar-icon {
    display: flex; align-items: center; justify-content: center;
    width: 30px; height: 30px; border-radius: 6px;
    color: rgba(255,255,255,.55); cursor: pointer;
    transition: all var(--transition); background: none; border: none; text-decoration: none;
}
.mc1-topbar-icon:hover { color: #fff; background: rgba(255,255,255,.1); }
.mc1-topbar-icon svg { width: 16px; height: 16px; }

.mc1-topbar-divider { width: 1px; height: 20px; background: rgba(255,255,255,.12); flex-shrink: 0; }

/* Mode selector */
.mc1-mode-wrap { position: relative; }
.mc1-mode-btn {
    display: flex; align-items: center; gap: .4rem;
    padding: 3px 10px 3px 7px; border-radius: 20px; cursor: pointer;
    border: 1px solid rgba(255,255,255,.15); background: rgba(255,255,255,.06);
    font-family: var(--font); font-size: .72rem; font-weight: 600;
    letter-spacing: .02em; transition: all var(--transition); color: rgba(255,255,255,.85);
}
.mc1-mode-btn:hover { background: rgba(255,255,255,.12); border-color: rgba(255,255,255,.25); }
.mc1-mode-btn svg { width: 14px; height: 14px; flex-shrink: 0; }
.mc1-mode-btn .mc1-mode-dot {
    width: 7px; height: 7px; border-radius: 50%; flex-shrink: 0;
    box-shadow: 0 0 4px currentColor;
}
.mc1-mode-btn[data-mode="homelab"] .mc1-mode-dot { background: #4ade80; color: #4ade80; }
.mc1-mode-btn[data-mode="cloud"] .mc1-mode-dot { background: #60a5fa; color: #60a5fa; }
.mc1-mode-dropdown {
    position: absolute; top: calc(100% + 8px); right: 0; z-index: 500;
    min-width: 240px; background: #fff; border-radius: var(--radius-lg);
    box-shadow: var(--mega-shadow); border: 1px solid var(--border-light);
    opacity: 0; visibility: hidden; transform: translateY(-4px);
    transition: all .15s ease; overflow: hidden;
}
.mc1-mode-wrap.open .mc1-mode-dropdown { opacity: 1; visibility: visible; transform: translateY(0); }
.mc1-mode-option {
    display: flex; align-items: center; gap: .65rem; width: 100%;
    padding: .7rem .85rem; cursor: pointer; border: none; background: none;
    font-family: var(--font); font-size: .82rem; font-weight: 500;
    color: var(--text-primary); transition: background var(--transition);
}
.mc1-mode-option:hover { background: var(--bg-accent); }
.mc1-mode-option.active { background: rgba(14,165,233,.06); }
.mc1-mode-option .mc1-mo-icon {
    width: 32px; height: 32px; border-radius: 8px; display: flex;
    align-items: center; justify-content: center; flex-shrink: 0;
}
.mc1-mode-option .mc1-mo-label { font-weight: 600; font-size: .82rem; }
.mc1-mode-option .mc1-mo-desc { font-size: .68rem; color: var(--text-secondary); margin-top: 1px; }
.mc1-mode-option .mc1-mo-check { margin-left: auto; color: var(--mcaster-blue); font-size: .9rem; }

/* User dropdown */
.mc1-user-wrap { position: relative; }
.mc1-user-btn {
    display: flex; align-items: center; gap: .4rem;
    background: none; border: none; color: rgba(255,255,255,.8);
    font-family: var(--font); font-size: .78rem; font-weight: 500;
    cursor: pointer; padding: 4px 8px; border-radius: 6px;
    transition: all var(--transition);
}
.mc1-user-btn:hover { color: #fff; background: rgba(255,255,255,.08); }
.mc1-user-btn svg { width: 12px; height: 12px; opacity: .5; transition: transform var(--transition); }
.mc1-user-wrap.open .mc1-user-btn svg { transform: rotate(180deg); }

.mc1-user-dropdown {
    position: absolute; top: calc(100% + 6px); right: 0; z-index: 500;
    min-width: 200px; background: #fff; border-radius: var(--radius-lg);
    box-shadow: var(--mega-shadow); border: 1px solid var(--border-light);
    opacity: 0; visibility: hidden; transform: translateY(-4px);
    transition: all .15s ease;
}
.mc1-user-wrap.open .mc1-user-dropdown { opacity: 1; visibility: visible; transform: translateY(0); }
.mc1-user-dropdown a, .mc1-user-dropdown button {
    display: flex; align-items: center; gap: .5rem;
    width: 100%; padding: .5rem .85rem;
    font-size: .8rem; color: var(--text-primary); font-weight: 500;
    text-decoration: none; background: none; border: none;
    font-family: var(--font); cursor: pointer;
    transition: background var(--transition);
}
.mc1-user-dropdown a:hover, .mc1-user-dropdown button:hover { background: var(--mega-hover); color: var(--mcaster-blue); }
.mc1-user-dropdown .mc1-dd-divider { height: 1px; background: var(--border-light); margin: .25rem 0; }
.mc1-user-dropdown .mc1-dd-label { padding: .4rem .85rem; font-size: .65rem; color: var(--text-light); text-transform: uppercase; letter-spacing: .08em; font-weight: 700; }

/* ========================================
   TIER 2: SERVICE TABS BAR
   ======================================== */
.mc1-servicebar {
    position: sticky; top: var(--topbar-h); z-index: 190;
    background: #1a365d;
    height: var(--servicebar-h);
    display: flex; align-items: stretch;
    border-bottom: 1px solid rgba(255,255,255,.06);
    box-shadow: 0 1px 4px rgb(0 0 0 / 0.15);
}
.mc1-servicebar-scroll {
    display: flex; align-items: stretch; flex: 1; overflow-x: auto;
    scrollbar-width: none; -ms-overflow-style: none;
    scroll-behavior: smooth; padding: 0 .25rem;
}
.mc1-servicebar-scroll::-webkit-scrollbar { display: none; }

.mc1-servicebar-arrow {
    display: none; align-items: center; justify-content: center;
    width: 28px; flex-shrink: 0;
    background: linear-gradient(90deg, #1a365d 60%, transparent);
    color: rgba(255,255,255,.5); cursor: pointer;
    border: none; font-size: .85rem;
    transition: color var(--transition);
}
.mc1-servicebar-arrow:hover { color: #fff; }
.mc1-servicebar-arrow.mc1-arrow-right { background: linear-gradient(270deg, #1a365d 60%, transparent); }
.mc1-servicebar-overflow .mc1-servicebar-arrow { display: flex; }

/* Individual tab */
.mc1-svc-tab {
    display: flex; align-items: center; gap: .35rem;
    padding: 0 .85rem; white-space: nowrap;
    color: rgba(255,255,255,.6); font-size: .76rem; font-weight: 600;
    cursor: pointer; position: relative; flex-shrink: 0;
    border: none; background: none; font-family: var(--font);
    transition: all var(--transition); letter-spacing: .01em;
    border-bottom: 2px solid transparent;
}
.mc1-svc-tab:hover { color: rgba(255,255,255,.9); background: rgba(255,255,255,.04); }
.mc1-svc-tab.active { color: #fff; border-bottom-color: var(--mcaster-blue); }
.mc1-svc-tab.open { color: #fff; background: rgba(255,255,255,.06); }
.mc1-svc-tab svg { width: 14px; height: 14px; opacity: .7; }
.mc1-svc-tab .mc1-tab-caret { width: 10px; height: 10px; opacity: .4; margin-left: 2px; transition: transform var(--transition); }
.mc1-svc-tab.open .mc1-tab-caret { transform: rotate(180deg); }

/* ========================================
   MEGA MENU DROPDOWN
   ======================================== */
.mc1-mega-overlay {
    position: fixed; inset: 0; z-index: 180;
    background: rgba(0,0,0,.15);
    backdrop-filter: blur(2px); -webkit-backdrop-filter: blur(2px);
    opacity: 0; visibility: hidden;
    transition: all .2s ease;
}
.mc1-mega-overlay.open { opacity: 1; visibility: visible; }

.mc1-mega-panel {
    position: fixed;
    top: calc(var(--topbar-h) + var(--servicebar-h));
    left: 0; right: 0; z-index: 185;
    background: var(--mega-bg);
    border-bottom: 1px solid var(--border-light);
    box-shadow: var(--mega-shadow);
    max-height: 0; overflow: hidden;
    transition: max-height .25s ease, opacity .2s ease;
    opacity: 0;
}
.mc1-mega-panel.open { max-height: 420px; opacity: 1; }
.mc1-mega-inner { padding: 1.2rem 2rem 1.5rem; max-width: 1200px; margin: 0 auto; }
.mc1-mega-title { font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .1em; color: var(--text-light); margin-bottom: .8rem; padding-bottom: .4rem; border-bottom: 1px solid var(--border-light); }
.mc1-mega-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: .35rem; }

.mc1-mega-link {
    display: flex; align-items: flex-start; gap: .6rem;
    padding: .55rem .7rem; border-radius: var(--radius);
    text-decoration: none; color: var(--text-primary);
    transition: all var(--transition);
}
.mc1-mega-link:hover { background: var(--mega-hover); color: var(--mcaster-blue); }
.mc1-mega-link:hover .mc1-mega-link-icon { opacity: 1; }
.mc1-mega-link-icon { width: 28px; height: 28px; flex-shrink: 0; border-radius: 6px; display: flex; align-items: center; justify-content: center; opacity: .75; transition: opacity var(--transition); }
.mc1-mega-link-icon svg { width: 16px; height: 16px; }
.mc1-mega-link-text { flex: 1; min-width: 0; }
.mc1-mega-link-name { font-size: .82rem; font-weight: 600; line-height: 1.2; }
.mc1-mega-link-desc { font-size: .7rem; color: var(--text-secondary); line-height: 1.3; margin-top: 1px; }

/* ========================================
   TIER 3: BREADCRUMB BAR
   ======================================== */
.mc1-breadcrumb-bar {
    position: sticky; top: calc(var(--topbar-h) + var(--servicebar-h)); z-index: 170;
    background: var(--bg-white);
    height: var(--breadcrumb-h);
    padding: 0 1.25rem;
    display: flex; align-items: center; justify-content: space-between;
    border-bottom: 1px solid var(--border-light);
    font-size: .78rem;
}
.mc1-breadcrumbs { display: flex; align-items: center; gap: .4rem; color: var(--text-light); }
.mc1-breadcrumbs a { color: var(--text-secondary); font-weight: 500; }
.mc1-breadcrumbs a:hover { color: var(--mcaster-blue); }
.mc1-breadcrumbs svg { width: 12px; height: 12px; flex-shrink: 0; color: var(--text-light); }
.mc1-breadcrumbs .mc1-bc-current { color: var(--text-primary); font-weight: 600; }

.mc1-breadcrumb-right { display: flex; align-items: center; gap: .6rem; }
.mc1-zone-sel {
    background: var(--bg-accent); border: 1px solid var(--border-light);
    color: var(--text-primary); padding: 3px 8px; border-radius: 6px;
    font-size: .75rem; font-family: var(--font); cursor: pointer; outline: none;
}
.mc1-zone-sel:focus { border-color: var(--mcaster-blue); }

/* ========================================
   MAIN CONTENT
   ======================================== */
.mc1-main { padding: 1.5rem 2rem; min-height: calc(100vh - var(--header-total-h)); background: var(--bg-light); }
.page-header { margin-bottom: 1.5rem; }
.page-header h1 { font-size: 1.4rem; font-weight: 800; color: #111827; }
.page-header p { font-size: .88rem; color: var(--text-secondary); margin-top: .25rem; }

/* ── Cards ── */
.card { background: var(--bg-white); border: 1px solid var(--border-light); border-radius: var(--radius-xl); padding: 1.25rem; transition: all var(--transition); box-shadow: var(--shadow-soft); }
.card:hover { box-shadow: var(--shadow-medium); border-color: var(--mcaster-blue); transform: translateY(-1px); }
.card-header { font-weight: 700; font-size: .9rem; color: #111827; padding-bottom: .6rem; border-bottom: 1px solid var(--border-light); margin-bottom: .8rem; display: flex; align-items: center; justify-content: space-between; gap: .5rem; }
.card h3 { font-size: 1rem; font-weight: 700; margin-bottom: .4rem; color: var(--text-primary); }
.card p { font-size: .85rem; color: var(--text-secondary); }

/* ── Grids ── */
.grid-4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 1rem; }
.grid-3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: 1rem; }
.grid-2 { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1rem; }

/* ── Stat Cards ── */
.stat-card { background: var(--bg-white); border: 1px solid var(--border-light); border-radius: var(--radius-lg); padding: 1.2rem; text-align: center; box-shadow: var(--shadow-soft); transition: all var(--transition); }
.stat-card:hover { box-shadow: var(--shadow-medium); transform: translateY(-2px); }
.stat-value { font-size: 1.8rem; font-weight: 800; background: var(--gradient-brand); -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text; }
.stat-label { color: var(--text-secondary); font-size: .78rem; margin-top: .2rem; font-weight: 500; }

/* ── Buttons ── */
.btn { display: inline-flex; align-items: center; gap: .4rem; padding: .5rem 1rem; border-radius: var(--radius); font-size: .85rem; font-weight: 600; cursor: pointer; border: none; transition: all var(--transition); text-decoration: none; }
.btn:hover { transform: translateY(-1px); box-shadow: var(--shadow-medium); }
.btn-primary { background: var(--gradient-brand); color: white; }
.btn-primary:hover { color: white; }
.btn-danger { background: var(--red); color: white; }
.btn-danger:hover { background: #dc2626; color: white; }
.btn-ghost { background: transparent; border: 1px solid var(--border-medium); color: var(--text-secondary); }
.btn-ghost:hover { border-color: var(--mcaster-blue); color: var(--mcaster-blue); background: rgba(14,165,233,.04); }
.btn-sm { padding: .3rem .65rem; font-size: .78rem; }
.btn-xs { padding: .2rem .5rem; font-size: .72rem; }

/* ── Badges ── */
.badge { display: inline-flex; align-items: center; gap: 4px; padding: .2rem .55rem; border-radius: 9999px; font-size: .7rem; font-weight: 600; letter-spacing: .02em; }
.badge-running, .badge-green { background: rgba(34,197,94,.1); color: var(--dnas-green); }
.badge-stopped, .badge-red { background: rgba(239,68,68,.1); color: var(--red); }
.badge-warning, .badge-amber { background: rgba(255,196,46,.15); color: #b8860b; }
.badge-blue { background: rgba(14,165,233,.1); color: var(--mcaster-blue); }
.badge-purple { background: rgba(139,92,246,.1); color: var(--purple); }
.badge-gray { background: var(--bg-accent); color: var(--text-secondary); }

/* ── Tabs ── */
.tabs { display: flex; gap: 2px; border-bottom: 2px solid var(--border-light); margin-bottom: 1rem; flex-wrap: wrap; }
.tab { background: none; border: none; color: var(--text-secondary); padding: .6rem 1rem; cursor: pointer; border-bottom: 2px solid transparent; font-size: .85rem; font-family: var(--font); font-weight: 500; transition: all var(--transition); margin-bottom: -2px; }
.tab:hover { color: var(--mcaster-blue); }
.tab.active { color: var(--mcaster-blue); border-bottom-color: var(--mcaster-blue); font-weight: 600; }
.tab-content { display: none; }
.tab-content.active { display: block; }
.subtabs { display: flex; gap: 2px; }
.subtab { background: var(--bg-accent); border: 1px solid var(--border-light); color: var(--text-secondary); padding: .4rem .8rem; cursor: pointer; border-radius: var(--radius) var(--radius) 0 0; font-size: .82rem; font-family: var(--font); font-weight: 500; }
.subtab.active { background: var(--bg-white); color: var(--mcaster-blue); border-bottom-color: var(--bg-white); font-weight: 600; }

/* ── Data Table ── */
.data-table { width: 100%; border-collapse: collapse; font-size: .82rem; }
.data-table th { text-align: left; padding: .5rem .7rem; background: var(--bg-accent); color: var(--text-secondary); font-weight: 600; font-size: .72rem; text-transform: uppercase; letter-spacing: .05em; border-bottom: 2px solid var(--border-light); }
.data-table td { padding: .5rem .7rem; border-bottom: 1px solid var(--border-light); }
.data-table tr:hover td { background: rgba(14,165,233,.03); }

/* ── Log Output ── */
.log-output { background: var(--mc1-navy); border: 1px solid var(--border-light); border-radius: var(--radius-lg); padding: 1rem; font-family: var(--mono); font-size: .78rem; color: #d1d5db; line-height: 1.7; max-height: 400px; overflow-y: auto; white-space: pre-wrap; word-break: break-all; }

/* ── Alert ── */
.alert { border-radius: var(--radius-lg); padding: .6rem 1rem; margin-bottom: 1rem; font-size: .85rem; }

/* ── Toast ── */
#ss-toast { position: fixed; bottom: 1rem; right: 1rem; z-index: 9999; display: flex; flex-direction: column; gap: .4rem; }

/* ── Backward compat: .main alias ── */
.main { flex: 1; padding: 1.5rem 2rem; min-width: 0; background: var(--bg-light); }

/* ── Responsive ── */
@media (max-width: 1024px) {
    .grid-4 { grid-template-columns: repeat(2, 1fr); }
    .mc1-mega-grid { grid-template-columns: repeat(2, 1fr); }
    .mc1-topbar-search { flex: 0 1 220px; margin: 0 .75rem; }
}
@media (max-width: 768px) {
    .grid-4, .grid-3, .grid-2 { grid-template-columns: 1fr; }
    .mc1-main { padding: 1rem .75rem; }
    .main { padding: 1rem .75rem; }
    .mc1-topbar { padding: 0 .6rem; }
    .mc1-topbar-search { display: none; }
    .mc1-clock-date { display: none; }
    table { display: block; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .mc1-mega-grid { grid-template-columns: 1fr; }
    .mc1-mega-inner { padding: 1rem; }
    .mc1-mega-panel.open { max-height: 80vh; overflow-y: auto; }
}
</style>
</head>
<body>

<?php
/* ── Zone / category mapping ── */
$_zone_map = [
    'dashboard'=>'compute','kubernetes'=>'compute','kubernetes-wizard'=>'compute','containers'=>'compute','compose'=>'compute',
    'vms'=>'compute','vms-launch'=>'compute','vms-types'=>'compute','vms-mc1m'=>'compute','vms-hypervisors'=>'compute',
    'podaf'=>'compute',
    's3'=>'storage','volumes'=>'storage','vms-volumes'=>'storage','registries'=>'storage',
    'networking'=>'networking','dns'=>'networking','dns-zones'=>'networking','dns-health'=>'networking','loadbalancers'=>'networking','nginx'=>'networking',
    'iam'=>'security','security-kms'=>'security','credentials'=>'security','certificates'=>'security','vms-firewall'=>'security','audit'=>'security','alerts'=>'security',
    'helm'=>'cicd','pipelines'=>'cicd','images'=>'cicd','packages'=>'cicd',
    'monitoring'=>'observability','agents'=>'observability','terminal'=>'observability',
    'mail'=>'comms','mail-users'=>'comms','mc1-notify'=>'comms',
];
$_zone_labels = [
    'compute'=>'MC1 Compute',
    'storage'=>'MC1 Store',
    'networking'=>'MC1 Net',
    'cicd'=>'MC1 Ops',
    'security'=>'MC1 Sec',
    'observability'=>'MC1 Watch',
    'comms'=>'MC1 Comms',
];
$_zone_full_labels = [
    'compute'=>'Compute',
    'storage'=>'Storage',
    'networking'=>'Networking',
    'cicd'=>'CI/CD & Delivery',
    'security'=>'Security & Identity',
    'observability'=>'Observability',
];
$_current_zone = $_zone_map[$page_id ?? ''] ?? 'compute';
$_zone_label = $_zone_full_labels[$_current_zone] ?? '';
$_user_display = h(ss_current_user()['display_name'] ?? ss_current_user()['username'] ?? 'Guest');
$_ss_mode = $_COOKIE['SS_MODE'] ?? 'homelab'; // 'homelab' or 'cloud'
$_ss_mode_label = $_ss_mode === 'cloud' ? 'Public Cloud' : 'Home Lab';
?>

<!-- ============================================================
     TIER 1 — TOP BAR
     ============================================================ -->
<header class="mc1-topbar">
    <a href="/dashboard.php" class="mc1-topbar-brand">
        <svg width="30" height="30" viewBox="0 0 32 32" fill="none">
            <defs><linearGradient id="mc1tg" x1="0" y1="0" x2="32" y2="32"><stop stop-color="#0ea5e9"/><stop offset="1" stop-color="#22c55e"/></linearGradient></defs>
            <rect x="2" y="2" width="28" height="28" rx="6" stroke="url(#mc1tg)" stroke-width="2" fill="none"/>
            <rect x="6" y="5" width="20" height="6" rx="2" fill="url(#mc1tg)" opacity=".5"/>
            <circle cx="9" cy="8" r="1.2" fill="#fff" opacity=".9"/>
            <circle cx="12.5" cy="8" r="1.2" fill="#fff" opacity=".5"/>
            <rect x="6" y="13" width="20" height="6" rx="2" fill="url(#mc1tg)" opacity=".35"/>
            <circle cx="9" cy="16" r="1.2" fill="#fff" opacity=".9"/>
            <circle cx="12.5" cy="16" r="1.2" fill="#fff" opacity=".5"/>
            <rect x="6" y="21" width="20" height="6" rx="2" fill="url(#mc1tg)" opacity=".2"/>
            <circle cx="9" cy="24" r="1.2" fill="#fff" opacity=".9"/>
            <circle cx="12.5" cy="24" r="1.2" fill="#fff" opacity=".5"/>
        </svg>
        <div class="mc1-topbar-brand-text">
            <span class="mc1-topbar-brand-name">Mcaster1 StackSmith</span>
            <span class="mc1-topbar-brand-sub">Cloud Lab Platform</span>
        </div>
    </a>

    <div class="mc1-topbar-search">
        <input type="text" id="mc1-search" placeholder="Search services...  &#8984;K" autocomplete="off">
    </div>

    <div class="mc1-topbar-right">
        <!-- Live Clock -->
        <div class="mc1-clock" id="mc1-clock" title="Click to change timezone">
            <span class="mc1-clock-12" id="mc1-clock-12">--:-- --</span>
            <span class="mc1-clock-24" id="mc1-clock-24">--:--</span>
            <span class="mc1-clock-date" id="mc1-clock-date">----</span>
        </div>

        <span class="mc1-topbar-divider"></span>

        <!-- Notification bell -->
        <button class="mc1-topbar-icon" title="Notifications">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 01-3.46 0"/>
            </svg>
        </button>

        <!-- Settings gear -->
        <a href="/settings.php" class="mc1-topbar-icon" title="Settings">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 01-2.83 2.83l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09A1.65 1.65 0 009 19.4a1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06A1.65 1.65 0 004.68 15a1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 012.83-2.83l.06.06A1.65 1.65 0 009 4.68a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06A1.65 1.65 0 0019.4 9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z"/>
            </svg>
        </a>

        <span class="mc1-topbar-divider"></span>

        <!-- Mode Selector -->
        <div class="mc1-mode-wrap" id="mc1-mode-wrap">
            <button class="mc1-mode-btn" data-mode="<?= h($_ss_mode) ?>" onclick="document.getElementById('mc1-mode-wrap').classList.toggle('open')">
                <span class="mc1-mode-dot"></span>
                <?= h($_ss_mode_label) ?>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:10px;height:10px;opacity:.5"><polyline points="6 9 12 15 18 9"/></svg>
            </button>
            <div class="mc1-mode-dropdown">
                <button class="mc1-mode-option<?= $_ss_mode === 'homelab' ? ' active' : '' ?>" onclick="mc1SetMode('homelab')">
                    <div class="mc1-mo-icon" style="background:rgba(74,222,128,.1)">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2"><rect x="2" y="3" width="20" height="7" rx="2"/><rect x="2" y="14" width="20" height="7" rx="2"/><circle cx="6" cy="6.5" r="1"/><circle cx="6" cy="17.5" r="1"/></svg>
                    </div>
                    <div>
                        <div class="mc1-mo-label">Home Lab</div>
                        <div class="mc1-mo-desc">KVM, Hyper-V, K8s, local infra</div>
                    </div>
                    <?php if ($_ss_mode === 'homelab'): ?><span class="mc1-mo-check">&#10003;</span><?php endif; ?>
                </button>
                <button class="mc1-mode-option<?= $_ss_mode === 'cloud' ? ' active' : '' ?>" onclick="mc1SetMode('cloud')">
                    <div class="mc1-mo-icon" style="background:rgba(96,165,250,.1)">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2"><path d="M18 10h-1.26A8 8 0 109 20h9a5 5 0 000-10z"/></svg>
                    </div>
                    <div>
                        <div class="mc1-mo-label">Public Cloud</div>
                        <div class="mc1-mo-desc">OVH, DNS, sites, deployments</div>
                    </div>
                    <?php if ($_ss_mode === 'cloud'): ?><span class="mc1-mo-check">&#10003;</span><?php endif; ?>
                </button>
            </div>
        </div>

        <span class="mc1-topbar-divider"></span>

        <!-- User dropdown -->
        <div class="mc1-user-wrap" id="mc1-user-wrap">
            <button class="mc1-user-btn" onclick="document.getElementById('mc1-user-wrap').classList.toggle('open')">
                <?= $_user_display ?>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
            </button>
            <div class="mc1-user-dropdown">
                <div class="mc1-dd-label">Account</div>
                <a href="/profile.php">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    Profile
                </a>
                <a href="/settings.php">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 01-2.83 2.83l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09A1.65 1.65 0 009 19.4a1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06A1.65 1.65 0 004.68 15a1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 012.83-2.83l.06.06A1.65 1.65 0 009 4.68a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06A1.65 1.65 0 0019.4 9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z"/></svg>
                    Settings
                </a>
                <a href="/preferences.php">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/></svg>
                    Preferences
                </a>
                <div class="mc1-dd-divider"></div>
                <button onclick="alert('Mcaster1 StackSmith v<?= h(SS_APP_VERSION ?? '0.1.0') ?>\nCelenite Stack Architecture\nBTHLCorp OpsEngineering')">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    About StackSmith
                </button>
                <div class="mc1-dd-divider"></div>
                <a href="/api/auth/v1/?action=logout" style="color:var(--red)">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                    Logout
                </a>
            </div>
        </div>
    </div>
</header>

<!-- ============================================================
     TIER 2 — SERVICE TABS BAR
     ============================================================ -->
<nav class="mc1-servicebar" id="mc1-servicebar">
    <button class="mc1-servicebar-arrow mc1-arrow-left" id="mc1-scroll-left" onclick="document.getElementById('mc1-tabs-scroll').scrollBy({left:-200,behavior:'smooth'})">&#9664;</button>
    <div class="mc1-servicebar-scroll" id="mc1-tabs-scroll">

    <?php if ($_ss_mode === 'homelab'): ?>
        <button class="mc1-svc-tab<?= $_current_zone === 'compute' ? ' active' : '' ?>" data-mega="compute" onclick="mc1ToggleMega('compute')">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="3" width="20" height="7" rx="2"/><rect x="2" y="14" width="20" height="7" rx="2"/><circle cx="6" cy="6.5" r="1"/><circle cx="6" cy="17.5" r="1"/></svg>
            MC1 Compute
            <svg class="mc1-tab-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
        </button>

        <button class="mc1-svc-tab<?= $_current_zone === 'storage' ? ' active' : '' ?>" data-mega="storage" onclick="mc1ToggleMega('storage')">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 5v6c0 1.66-4 3-9 3S3 12.66 3 11V5"/><path d="M21 11v6c0 1.66-4 3-9 3s-9-1.34-9-3v-6"/></svg>
            MC1 Store
            <svg class="mc1-tab-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
        </button>

        <button class="mc1-svc-tab<?= $_current_zone === 'networking' ? ' active' : '' ?>" data-mega="networking" onclick="mc1ToggleMega('networking')">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15 15 0 014 10 15 15 0 01-4 10 15 15 0 01-4-10A15 15 0 0112 2z"/></svg>
            MC1 Net
            <svg class="mc1-tab-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
        </button>

        <button class="mc1-svc-tab<?= $_current_zone === 'security' ? ' active' : '' ?>" data-mega="security" onclick="mc1ToggleMega('security')">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
            MC1 Sec
            <svg class="mc1-tab-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
        </button>

        <button class="mc1-svc-tab<?= $_current_zone === 'cicd' ? ' active' : '' ?>" data-mega="cicd" onclick="mc1ToggleMega('cicd')">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
            MC1 Ops
            <svg class="mc1-tab-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
        </button>

        <button class="mc1-svc-tab<?= $_current_zone === 'observability' ? ' active' : '' ?>" data-mega="observability" onclick="mc1ToggleMega('observability')">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>
            MC1 Watch
            <svg class="mc1-tab-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
        </button>

        <button class="mc1-svc-tab<?= $_current_zone === 'comms' ? ' active' : '' ?>" data-mega="comms" onclick="mc1ToggleMega('comms')">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
            MC1 Comms
            <svg class="mc1-tab-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
        </button>

    <?php else: /* Public Cloud mode */ ?>
        <a href="/cloud-servers.php" class="mc1-svc-tab<?= ($page_id ?? '') === 'cloud-servers' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="3" width="20" height="7" rx="2"/><rect x="2" y="14" width="20" height="7" rx="2"/><circle cx="6" cy="6.5" r="1"/><circle cx="6" cy="17.5" r="1"/></svg>
            Servers
        </a>

        <a href="/cloud-dns.php" class="mc1-svc-tab<?= ($page_id ?? '') === 'cloud-dns' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15 15 0 014 10 15 15 0 01-4 10 15 15 0 01-4-10A15 15 0 0112 2z"/></svg>
            DNS
        </a>

        <a href="/cloud-sites.php" class="mc1-svc-tab<?= ($page_id ?? '') === 'cloud-sites' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 3h18v13H3z" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="16" x2="15" y2="16"/><line x1="12" y1="16" x2="12" y2="21"/><line x1="8" y1="21" x2="16" y2="21"/></svg>
            Sites
        </a>

        <a href="/cloud-ssl.php" class="mc1-svc-tab<?= ($page_id ?? '') === 'cloud-ssl' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/><circle cx="12" cy="16" r="1"/></svg>
            SSL
        </a>

        <a href="/cloud-containers.php" class="mc1-svc-tab<?= ($page_id ?? '') === 'cloud-containers' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="2" width="9" height="9" rx="1"/><rect x="13" y="2" width="9" height="9" rx="1"/><rect x="2" y="13" width="9" height="9" rx="1"/><rect x="13" y="13" width="9" height="9" rx="1"/></svg>
            Containers
        </a>

        <a href="/cloud-db.php" class="mc1-svc-tab<?= ($page_id ?? '') === 'cloud-db' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 5v6c0 1.66-4 3-9 3S3 12.66 3 11V5"/><path d="M21 11v6c0 1.66-4 3-9 3s-9-1.34-9-3v-6"/></svg>
            Database
        </a>

        <a href="/cloud-deploy.php" class="mc1-svc-tab<?= ($page_id ?? '') === 'cloud-deploy' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/></svg>
            Deployments
        </a>

        <a href="/cloud-mail.php" class="mc1-svc-tab<?= ($page_id ?? '') === 'cloud-mail' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
            Mail
        </a>

        <a href="/cloud-monitoring.php" class="mc1-svc-tab<?= ($page_id ?? '') === 'cloud-monitoring' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>
            Monitoring
        </a>
    <?php endif; ?>

    </div>
    <button class="mc1-servicebar-arrow mc1-arrow-right" id="mc1-scroll-right" onclick="document.getElementById('mc1-tabs-scroll').scrollBy({left:200,behavior:'smooth'})">&#9654;</button>
</nav>

<!-- ── Mega Menu Overlay ── -->
<div class="mc1-mega-overlay" id="mc1-mega-overlay" onclick="mc1CloseMega()"></div>

<!-- ── Mega Menu: Compute ── -->
<div class="mc1-mega-panel" id="mc1-mega-compute">
    <div class="mc1-mega-inner">
        <div class="mc1-mega-title">MC1 Compute</div>
        <div class="mc1-mega-grid">
            <a href="/kubernetes.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(34,197,94,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#22c55e" stroke-width="2"><path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1K Clusters</div>
                    <div class="mc1-mega-link-desc">Kubernetes cluster management</div>
                </div>
            </a>
            <a href="/containers.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(14,165,233,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#0ea5e9" stroke-width="2"><rect x="2" y="6" width="20" height="12" rx="2"/><line x1="6" y1="10" x2="6" y2="14"/><line x1="10" y1="10" x2="10" y2="14"/><line x1="14" y1="10" x2="14" y2="14"/><line x1="18" y1="10" x2="18" y2="14"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Containers</div>
                    <div class="mc1-mega-link-desc">Podman container lifecycle</div>
                </div>
            </a>
            <a href="/compose.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(139,92,246,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#8b5cf6" stroke-width="2"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Compose</div>
                    <div class="mc1-mega-link-desc">Docker Compose stacks</div>
                </div>
            </a>
            <a href="/vms.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(249,115,22,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#f97316" stroke-width="2"><rect x="2" y="4" width="20" height="16" rx="2"/><line x1="2" y1="12" x2="22" y2="12"/><circle cx="7" cy="8" r="1.5"/><circle cx="7" cy="16" r="1.5"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Machines</div>
                    <div class="mc1-mega-link-desc">Virtual machine fleet</div>
                </div>
            </a>
            <a href="/kubernetes-wizard.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(29,233,182,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#1de9b6" stroke-width="2"><path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">K8s Wizard</div>
                    <div class="mc1-mega-link-desc">Deploy new K8s cluster</div>
                </div>
            </a>
            <a href="/podaf.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(239,68,68,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2"><path d="M12 2L2 7v6c0 5 4 9 10 9s10-4 10-9V7l-10-5z"/><path d="M9 12l2 2 4-4"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">PODAF</div>
                    <div class="mc1-mega-link-desc">Pod Application Firewall — mc1bd-agent fleet</div>
                </div>
            </a>
        </div>
    </div>
</div>

<!-- ── Mega Menu: Storage ── -->
<div class="mc1-mega-panel" id="mc1-mega-storage">
    <div class="mc1-mega-inner">
        <div class="mc1-mega-title">MC1 Store</div>
        <div class="mc1-mega-grid">
            <a href="/mc1obs.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(59,130,246,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="2"><path d="M4 4h16v16H4z" rx="2"/><path d="M4 9h16"/><path d="M9 4v16"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1OS Object Storage</div>
                    <div class="mc1-mega-link-desc">MinIO S3-compatible storage</div>
                </div>
            </a>
            <a href="/vms-volumes.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(251,191,36,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#d97706" stroke-width="2"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 5v6c0 1.66-4 3-9 3S3 12.66 3 11V5"/><path d="M21 11v6c0 1.66-4 3-9 3s-9-1.34-9-3v-6"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1Vol Block Storage</div>
                    <div class="mc1-mega-link-desc">Loopback volumes</div>
                </div>
            </a>
            <a href="/registries.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(236,72,153,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#ec4899" stroke-width="2"><rect x="2" y="2" width="20" height="20" rx="5"/><circle cx="12" cy="12" r="4"/><line x1="18" y1="6" x2="18.01" y2="6"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1R Registry</div>
                    <div class="mc1-mega-link-desc">Container image registry</div>
                </div>
            </a>
        </div>
    </div>
</div>

<!-- ── Mega Menu: Networking ── -->
<div class="mc1-mega-panel" id="mc1-mega-networking">
    <div class="mc1-mega-inner">
        <div class="mc1-mega-title">MC1 Net</div>
        <div class="mc1-mega-grid">
            <a href="/dns.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(96,165,250,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15 15 0 014 10 15 15 0 01-4 10 15 15 0 01-4-10A15 15 0 0112 2z"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 DNS</div>
                    <div class="mc1-mega-link-desc">BIND + Samba AD DNS management</div>
                </div>
            </a>
            <a href="/networking.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(6,182,212,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#06b6d4" stroke-width="2"><rect x="1" y="3" width="15" height="13" rx="2"/><path d="M16 8h2a2 2 0 012 2v8a2 2 0 01-2 2H8a2 2 0 01-2-2v-2"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 VPC</div>
                    <div class="mc1-mega-link-desc">VPC &amp; subnet management</div>
                </div>
            </a>
            <a href="/loadbalancers.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(14,165,233,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#0ea5e9" stroke-width="2"><circle cx="12" cy="5" r="3"/><circle cx="5" cy="19" r="3"/><circle cx="19" cy="19" r="3"/><line x1="12" y1="8" x2="5" y2="16"/><line x1="12" y1="8" x2="19" y2="16"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Load Balancer</div>
                    <div class="mc1-mega-link-desc">Traffic distribution</div>
                </div>
            </a>
            <a href="/nginx.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(34,197,94,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2"><path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Proxy</div>
                    <div class="mc1-mega-link-desc">Reverse proxy config</div>
                </div>
            </a>
        </div>
    </div>
</div>

<!-- ── Mega Menu: Security ── -->
<div class="mc1-mega-panel" id="mc1-mega-security">
    <div class="mc1-mega-inner">
        <div class="mc1-mega-title">MC1 Sec</div>
        <div class="mc1-mega-grid">
            <a href="/iam.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(255,196,46,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#d97706" stroke-width="2"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 IAM</div>
                    <div class="mc1-mega-link-desc">Identity &amp; Active Directory</div>
                </div>
            </a>
            <a href="/security-kms.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(139,92,246,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#8b5cf6" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 KMS</div>
                    <div class="mc1-mega-link-desc">Key management &amp; SOPS</div>
                </div>
            </a>
            <a href="/certificates.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(34,197,94,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#22c55e" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="M9 12l2 2 4-4"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Certs</div>
                    <div class="mc1-mega-link-desc">PKI certificate manager</div>
                </div>
            </a>
            <a href="/vms-firewall.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(249,115,22,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#f97316" stroke-width="2"><path d="M12 2L4 6v6c0 5.5 3.4 10.7 8 12 4.6-1.3 8-6.5 8-12V6l-8-4z"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Firewall</div>
                    <div class="mc1-mega-link-desc">Security groups &amp; rules</div>
                </div>
            </a>
            <a href="/audit.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(236,72,153,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#ec4899" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Audit</div>
                    <div class="mc1-mega-link-desc">Compliance &amp; event trail</div>
                </div>
            </a>
            <a href="/credentials.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(14,165,233,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#0ea5e9" stroke-width="2"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 11-7.78 7.78 5.5 5.5 0 017.78-7.78zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Secrets</div>
                    <div class="mc1-mega-link-desc">Encrypted credential store</div>
                </div>
            </a>
            <a href="/alerts.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(239,68,68,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Alerts</div>
                    <div class="mc1-mega-link-desc">Security policies</div>
                </div>
            </a>
        </div>
    </div>
</div>

<!-- ── Mega Menu: CI/CD ── -->
<div class="mc1-mega-panel" id="mc1-mega-cicd">
    <div class="mc1-mega-inner">
        <div class="mc1-mega-title">MC1 Ops</div>
        <div class="mc1-mega-grid">
            <a href="/helm.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(139,92,246,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#8b5cf6" stroke-width="2"><path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Helm</div>
                    <div class="mc1-mega-link-desc">Helm chart management</div>
                </div>
            </a>
            <a href="/pipelines.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(14,165,233,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#0ea5e9" stroke-width="2"><circle cx="18" cy="18" r="3"/><circle cx="6" cy="6" r="3"/><path d="M13 6h3a2 2 0 012 2v7"/><path d="M6 9v12"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Pipelines</div>
                    <div class="mc1-mega-link-desc">CI/CD workflows</div>
                </div>
            </a>
            <a href="/images.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(34,197,94,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#22c55e" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Images</div>
                    <div class="mc1-mega-link-desc">Container images</div>
                </div>
            </a>
            <a href="/packages.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(249,115,22,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#f97316" stroke-width="2"><line x1="16.5" y1="9.4" x2="7.5" y2="4.21"/><path d="M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 003 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0021 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Packages</div>
                    <div class="mc1-mega-link-desc">System packages</div>
                </div>
            </a>
        </div>
    </div>
</div>

<!-- ── Mega Menu: Observability ── -->
<div class="mc1-mega-panel" id="mc1-mega-observability">
    <div class="mc1-mega-inner">
        <div class="mc1-mega-title">MC1 Watch</div>
        <div class="mc1-mega-grid">
            <a href="/monitoring.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(236,72,153,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#ec4899" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Monitor</div>
                    <div class="mc1-mega-link-desc">Infrastructure metrics</div>
                </div>
            </a>
            <a href="/agents.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(29,233,182,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#1de9b6" stroke-width="2"><rect x="4" y="4" width="16" height="16" rx="2"/><rect x="9" y="9" width="6" height="6"/><line x1="9" y1="1" x2="9" y2="4"/><line x1="15" y1="1" x2="15" y2="4"/><line x1="9" y1="20" x2="9" y2="23"/><line x1="15" y1="20" x2="15" y2="23"/><line x1="20" y1="9" x2="23" y2="9"/><line x1="20" y1="14" x2="23" y2="14"/><line x1="1" y1="9" x2="4" y2="9"/><line x1="1" y1="14" x2="4" y2="14"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Agents</div>
                    <div class="mc1-mega-link-desc">StackSmith agent fleet</div>
                </div>
            </a>
            <a href="/terminal.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(100,116,139,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2"><polyline points="4 17 10 11 4 5"/><line x1="12" y1="19" x2="20" y2="19"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Terminal</div>
                    <div class="mc1-mega-link-desc">Web SSH terminal</div>
                </div>
            </a>
        </div>
    </div>
</div>

<!-- ── Mega Menu: Comms ── -->
<div class="mc1-mega-panel" id="mc1-mega-comms">
    <div class="mc1-mega-inner">
        <div class="mc1-mega-title">MC1 Comms</div>
        <div class="mc1-mega-grid">
            <a href="/mail.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(45,212,191,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#0d9488" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Mail (Homelab)</div>
                    <div class="mc1-mega-link-desc">Overview &mdash; Postfix + Dovecot + Rspamd</div>
                </div>
            </a>
            <a href="/mail-domains.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(20,184,166,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#14b8a6" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 014 10 15.3 15.3 0 01-4 10 15.3 15.3 0 01-4-10A15.3 15.3 0 0112 2z"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">Mail Domains</div>
                    <div class="mc1-mega-link-desc">.local domains, DKIM, SPF/DMARC</div>
                </div>
            </a>
            <a href="/mail-mailboxes.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(139,92,246,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#8b5cf6" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">Mailboxes</div>
                    <div class="mc1-mega-link-desc">Virtual mailbox CRUD + password reset</div>
                </div>
            </a>
            <a href="/mail-aliases.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(45,212,191,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#2dd4bf" stroke-width="2"><path d="M5 12h10M11 8l4 4-4 4"/><circle cx="19" cy="12" r="2"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">Aliases &amp; Forwarding</div>
                    <div class="mc1-mega-link-desc">Virtual aliases (forward source &rarr; destination)</div>
                </div>
            </a>
            <a href="/mail-relay.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(6,182,212,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#06b6d4" stroke-width="2"><rect x="3" y="9" width="6" height="6" rx="1"/><rect x="15" y="9" width="6" height="6" rx="1"/><line x1="9" y1="12" x2="15" y2="12"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">Relay &amp; Transport</div>
                    <div class="mc1-mega-link-desc">mynetworks, relay_domains, transport map</div>
                </div>
            </a>
            <a href="/mail-spam.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(244,63,94,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#f43f5e" stroke-width="2"><path d="M12 2L2 12l10 10 10-10L12 2z"/><line x1="9" y1="9" x2="15" y2="15"/><line x1="15" y1="9" x2="9" y2="15"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">Spam (Rspamd)</div>
                    <div class="mc1-mega-link-desc">Rspamd stats, scan history, controls</div>
                </div>
            </a>
            <a href="/mail-queue.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(34,197,94,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#22c55e" stroke-width="2"><rect x="3" y="5" width="18" height="3" rx="1"/><rect x="3" y="11" width="18" height="3" rx="1"/><rect x="3" y="17" width="18" height="3" rx="1"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">Mail Queue</div>
                    <div class="mc1-mega-link-desc">Inspect / flush / hold / delete queued mail</div>
                </div>
            </a>
            <a href="/mail-logs.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(15,23,42,.08)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#0f172a" stroke-width="2"><rect x="4" y="3" width="16" height="18" rx="1.5"/><line x1="7" y1="8" x2="17" y2="8"/><line x1="7" y1="12" x2="14" y2="12"/><line x1="7" y1="16" x2="16" y2="16"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">Mail Logs</div>
                    <div class="mc1-mega-link-desc">Live tail of mail.log + service logs</div>
                </div>
            </a>
            <a href="/mc1-notify.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(245,158,11,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">MC1 Notify</div>
                    <div class="mc1-mega-link-desc">SNS-style notification topics</div>
                </div>
            </a>
            <a href="/mail-fetch.php" class="mc1-mega-link">
                <div class="mc1-mega-link-icon" style="background:rgba(13,148,136,.1)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="#0d9488" stroke-width="2"><path d="M3 12a9 9 0 0115-6.7l3-3v8h-8"/><path d="M21 12a9 9 0 01-15 6.7l-3 3v-8h8"/></svg>
                </div>
                <div class="mc1-mega-link-text">
                    <div class="mc1-mega-link-name">Fetch / IMAP Sync</div>
                    <div class="mc1-mega-link-desc">One-way IMAP pull from Gmail / Outlook / public-cloud / any IMAP</div>
                </div>
            </a>
        </div>
    </div>
</div>

<!-- ============================================================
     TIER 3 — BREADCRUMB BAR
     ============================================================ -->
<div class="mc1-breadcrumb-bar">
    <div class="mc1-breadcrumbs">
        <a href="/dashboard.php" title="Home">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
        </a>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        <a href="/dashboard.php">StackSmith</a>
        <?php if ($_zone_label): ?>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        <span><?= h($_zone_label) ?></span>
        <?php endif; ?>
        <?php if (!empty($page_title) && ($page_title ?? '') !== 'Dashboard'): ?>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        <span class="mc1-bc-current"><?= h($page_title) ?></span>
        <?php endif; ?>
    </div>
    <div class="mc1-breadcrumb-right">
        <select class="mc1-zone-sel" id="mc1-zone-sel" onchange="mc1SwitchZone(this.value)">
            <option value="compute"<?= $_current_zone === 'compute' ? ' selected' : '' ?>>Compute</option>
            <option value="storage"<?= $_current_zone === 'storage' ? ' selected' : '' ?>>Storage</option>
            <option value="networking"<?= $_current_zone === 'networking' ? ' selected' : '' ?>>Networking</option>
            <option value="security"<?= $_current_zone === 'security' ? ' selected' : '' ?>>Security</option>
            <option value="cicd"<?= $_current_zone === 'cicd' ? ' selected' : '' ?>>CI/CD</option>
            <option value="observability"<?= $_current_zone === 'observability' ? ' selected' : '' ?>>Observability</option>
        </select>
    </div>
</div>

<main class="mc1-main">
<div id="ss-toast"></div>

<script>
/* ── Live Clock ── */
(function() {
    function getCookieVal(name) {
        var m = document.cookie.match(new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'));
        return m ? decodeURIComponent(m[1]) : null;
    }
    var tz = getCookieVal('mc1_tz') || 'America/Los_Angeles';
    function tick() {
        try {
            var now = new Date();
            var o12 = {hour:'numeric', minute:'2-digit', hour12:true, timeZone:tz};
            var o24 = {hour:'2-digit', minute:'2-digit', hour12:false, timeZone:tz};
            var oDate = {weekday:'short', month:'short', day:'numeric', timeZone:tz};
            document.getElementById('mc1-clock-12').textContent = now.toLocaleTimeString('en-US', o12);
            document.getElementById('mc1-clock-24').textContent = now.toLocaleTimeString('en-GB', o24);
            document.getElementById('mc1-clock-date').textContent = now.toLocaleDateString('en-US', oDate);
        } catch(e) {}
    }
    tick();
    setInterval(tick, 1000);
    document.getElementById('mc1-clock').addEventListener('click', function() {
        var newTz = prompt('Enter timezone (e.g. America/New_York, Europe/London, Asia/Tokyo):', tz);
        if (newTz) {
            tz = newTz;
            document.cookie = 'mc1_tz=' + encodeURIComponent(tz) + ';path=/;max-age=31536000';
            tick();
        }
    });
})();

/* ── Mega Menu ── */
var _mc1OpenMega = null;
function mc1ToggleMega(cat) {
    if (_mc1OpenMega === cat) { mc1CloseMega(); return; }
    mc1CloseMega();
    _mc1OpenMega = cat;
    var panel = document.getElementById('mc1-mega-' + cat);
    var overlay = document.getElementById('mc1-mega-overlay');
    if (panel) panel.classList.add('open');
    if (overlay) overlay.classList.add('open');
    document.querySelectorAll('.mc1-svc-tab').forEach(function(t) {
        t.classList.toggle('open', t.getAttribute('data-mega') === cat);
    });
}
function mc1CloseMega() {
    _mc1OpenMega = null;
    document.querySelectorAll('.mc1-mega-panel.open').forEach(function(p) { p.classList.remove('open'); });
    var overlay = document.getElementById('mc1-mega-overlay');
    if (overlay) overlay.classList.remove('open');
    document.querySelectorAll('.mc1-svc-tab.open').forEach(function(t) { t.classList.remove('open'); });
}

/* Close mega on Escape */
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') { mc1CloseMega(); mc1CloseUserDD(); }
});

/* Close mega when clicking a link inside it */
document.querySelectorAll('.mc1-mega-link').forEach(function(a) {
    a.addEventListener('click', function() { mc1CloseMega(); });
});

/* ── Mode Selector ── */
function mc1SetMode(mode) {
    document.cookie = 'SS_MODE=' + mode + ';path=/;max-age=31536000;SameSite=Lax';
    window.location.reload();
}
function mc1CloseModeDD() {
    var w = document.getElementById('mc1-mode-wrap');
    if (w) w.classList.remove('open');
}
document.addEventListener('click', function(e) {
    var w = document.getElementById('mc1-mode-wrap');
    if (w && !w.contains(e.target)) mc1CloseModeDD();
});

/* ── User Dropdown ── */
function mc1CloseUserDD() {
    var w = document.getElementById('mc1-user-wrap');
    if (w) w.classList.remove('open');
}
document.addEventListener('click', function(e) {
    var w = document.getElementById('mc1-user-wrap');
    if (w && !w.contains(e.target)) mc1CloseUserDD();
});

/* ── Service bar scroll overflow detection ── */
(function() {
    var bar = document.getElementById('mc1-servicebar');
    var scroll = document.getElementById('mc1-tabs-scroll');
    if (!bar || !scroll) return;
    function checkOverflow() {
        bar.classList.toggle('mc1-servicebar-overflow', scroll.scrollWidth > scroll.clientWidth + 4);
    }
    checkOverflow();
    window.addEventListener('resize', checkOverflow);
})();

/* ── Zone selector in breadcrumb ── */
function mc1SwitchZone(zone) {
    var routes = {
        compute: '/kubernetes.php',
        storage: '/mc1obs.php',
        networking: '/dns.php',
        cicd: '/helm.php',
        security: '/iam.php',
        observability: '/monitoring.php'
    };
    if (routes[zone]) window.location.href = routes[zone];
}

/* ── Cmd+K search focus ── */
document.addEventListener('keydown', function(e) {
    if ((e.metaKey || e.ctrlKey) && e.key === 'k') {
        e.preventDefault();
        var s = document.getElementById('mc1-search');
        if (s) s.focus();
    }
});
</script>

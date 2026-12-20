<?php
/**
 * MC1 Cloud sidebar — Observability section.
 * Include after header.php. Wrap page content in:
 * <div class="ec2-layout"> <?php include 'sidebar' ?> <main class="ec2-main">...</main> </div>
 */
$_sb = basename($_SERVER['SCRIPT_NAME'], '.php');
if (!function_exists('_sbActive')) { function _sbActive(string $page): string { global $_sb; return $_sb === $page ? ' active' : ''; } }
?>
<aside class="ec2-sidebar">
    <div class="ec2-sidebar-heading">Metrics</div>
    <div class="ec2-sidebar-section">
        <a href="monitoring.php" class="ec2-sidebar-link<?= _sbActive('monitoring') ?>"><svg class="si" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="3" fill="url(#gObs1)" opacity=".85"/><path d="M6 16l3-4 3 2 4-6 2 3" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><defs><linearGradient id="gObs1" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#4ade80"/><stop offset="1" stop-color="#16a34a"/></linearGradient></defs></svg>Monitoring</a>
    </div>
    <div class="ec2-sidebar-heading">Fleet</div>
    <div class="ec2-sidebar-section">
        <a href="agents.php" class="ec2-sidebar-link<?= _sbActive('agents') ?>"><svg class="si" viewBox="0 0 24 24"><rect x="2" y="4" width="20" height="6" rx="2" fill="url(#gObs2)"/><rect x="5" y="6" width="2" height="2" rx="1" fill="#fff" opacity=".9"/><rect x="9" y="6" width="2" height="2" rx="1" fill="#fff" opacity=".6"/><circle cx="17" cy="7" r="1.5" fill="#fff" opacity=".8"/><rect x="2" y="14" width="20" height="6" rx="2" fill="url(#gObs2)" opacity=".7"/><rect x="5" y="16" width="2" height="2" rx="1" fill="#fff" opacity=".9"/><rect x="9" y="16" width="2" height="2" rx="1" fill="#fff" opacity=".6"/><circle cx="17" cy="17" r="1.5" fill="#fff" opacity=".8"/><defs><linearGradient id="gObs2" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#4ade80"/><stop offset="1" stop-color="#16a34a"/></linearGradient></defs></svg>Agents</a>
    </div>
</aside>

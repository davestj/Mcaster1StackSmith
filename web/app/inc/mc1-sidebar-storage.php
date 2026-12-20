<?php
/**
 * MC1 Cloud sidebar — Storage section.
 * Include after header.php. Wrap page content in:
 * <div class="ec2-layout"> <?php include 'sidebar' ?> <main class="ec2-main">...</main> </div>
 */
$_sb = basename($_SERVER['SCRIPT_NAME'], '.php');
if (!function_exists('_sbActive')) { function _sbActive(string $page): string { global $_sb; return $_sb === $page ? ' active' : ''; } }
?>
<aside class="ec2-sidebar">
    <div class="ec2-sidebar-heading">Object Storage</div>
    <div class="ec2-sidebar-section">
        <a href="mc1obs.php" class="ec2-sidebar-link<?= _sbActive('mc1obs') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M4 6a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2H4V6z" fill="url(#gSto1)"/><rect x="4" y="8" width="16" height="12" rx="0" fill="url(#gSto1)" opacity=".75"/><path d="M4 8h16" stroke="url(#gSto1)" stroke-width="1"/><circle cx="12" cy="14" r="2.5" fill="none" stroke="#fff" stroke-width="1.5" opacity=".8"/><path d="M12 11.5v-1M12 17.5v-1M9.5 14h-1M15.5 14h-1" stroke="#fff" stroke-width="1" stroke-linecap="round" opacity=".6"/><defs><linearGradient id="gSto1" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#fbbf24"/><stop offset="1" stop-color="#d97706"/></linearGradient></defs></svg>MC1OS Object Storage</a>
    </div>
    <div class="ec2-sidebar-heading">Block Storage</div>
    <div class="ec2-sidebar-section">
        <a href="vms-volumes.php" class="ec2-sidebar-link<?= _sbActive('vms-volumes') ?>"><svg class="si" viewBox="0 0 24 24"><ellipse cx="12" cy="7" rx="9" ry="4" fill="url(#gSto2)"/><path d="M3 7v5c0 2.2 4 4 9 4s9-1.8 9-4V7" fill="none" stroke="url(#gSto2)" stroke-width="1.8"/><path d="M3 12v5c0 2.2 4 4 9 4s9-1.8 9-4v-5" fill="none" stroke="url(#gSto2)" stroke-width="1.8" opacity=".6"/><defs><linearGradient id="gSto2" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#fbbf24"/><stop offset="1" stop-color="#d97706"/></linearGradient></defs></svg>MC1Vol Volumes</a>
    </div>
</aside>

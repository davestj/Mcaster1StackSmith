<?php
/**
 * MC1 Cloud sidebar — CI/CD section.
 * Include after header.php. Wrap page content in:
 * <div class="ec2-layout"> <?php include 'sidebar' ?> <main class="ec2-main">...</main> </div>
 */
$_sb = basename($_SERVER['SCRIPT_NAME'], '.php');
if (!function_exists('_sbActive')) { function _sbActive(string $page): string { global $_sb; return $_sb === $page ? ' active' : ''; } }
?>
<aside class="ec2-sidebar">
    <div class="ec2-sidebar-heading">Containers</div>
    <div class="ec2-sidebar-section">
        <a href="containers.php" class="ec2-sidebar-link<?= _sbActive('containers') ?>"><svg class="si" viewBox="0 0 24 24"><rect x="3" y="8" width="18" height="12" rx="2" fill="url(#gCI1)" opacity=".85"/><rect x="6" y="11" width="4" height="3" rx=".5" fill="#fff" opacity=".8"/><rect x="12" y="11" width="4" height="3" rx=".5" fill="#fff" opacity=".6"/><rect x="6" y="15.5" width="4" height="3" rx=".5" fill="#fff" opacity=".5"/><path d="M8 8V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v3" fill="none" stroke="url(#gCI1)" stroke-width="1.5"/><defs><linearGradient id="gCI1" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#c084fc"/><stop offset="1" stop-color="#7c3aed"/></linearGradient></defs></svg>Containers</a>
        <a href="registries.php" class="ec2-sidebar-link<?= _sbActive('registries') ?>"><svg class="si" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="3" fill="url(#gCI2)" opacity=".85"/><rect x="6" y="7" width="5" height="4" rx="1" fill="#fff" opacity=".8"/><rect x="13" y="7" width="5" height="4" rx="1" fill="#fff" opacity=".6"/><rect x="6" y="13" width="5" height="4" rx="1" fill="#fff" opacity=".6"/><rect x="13" y="13" width="5" height="4" rx="1" fill="#fff" opacity=".4"/><defs><linearGradient id="gCI2" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#c084fc"/><stop offset="1" stop-color="#7c3aed"/></linearGradient></defs></svg>Registries (MC1R)</a>
        <a href="helm.php" class="ec2-sidebar-link<?= _sbActive('helm') ?>"><svg class="si" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="url(#gCI3)" opacity=".85"/><circle cx="12" cy="12" r="3" fill="none" stroke="#fff" stroke-width="1.5"/><line x1="12" y1="3" x2="12" y2="9" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/><line x1="12" y1="15" x2="12" y2="21" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/><line x1="3.8" y1="7.5" x2="9.4" y2="10.5" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/><line x1="14.6" y1="13.5" x2="20.2" y2="16.5" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/><line x1="3.8" y1="16.5" x2="9.4" y2="13.5" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/><line x1="14.6" y1="10.5" x2="20.2" y2="7.5" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/><defs><linearGradient id="gCI3" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#c084fc"/><stop offset="1" stop-color="#7c3aed"/></linearGradient></defs></svg>Helm Charts</a>
    </div>
    <div class="ec2-sidebar-heading">Deployment</div>
    <div class="ec2-sidebar-section">
        <a href="pipelines.php" class="ec2-sidebar-link<?= _sbActive('pipelines') ?>"><svg class="si" viewBox="0 0 24 24"><circle cx="5" cy="12" r="2.5" fill="url(#gCI4)"/><circle cx="12" cy="12" r="2.5" fill="url(#gCI4)" opacity=".8"/><circle cx="19" cy="12" r="2.5" fill="url(#gCI4)" opacity=".6"/><path d="M7.5 12h2M14.5 12h2" stroke="url(#gCI4)" stroke-width="2" stroke-linecap="round"/><path d="M4 7l1-2h14l1 2" fill="none" stroke="url(#gCI4)" stroke-width="1.2" stroke-linecap="round" opacity=".5"/><path d="M4 17l1 2h14l1-2" fill="none" stroke="url(#gCI4)" stroke-width="1.2" stroke-linecap="round" opacity=".5"/><defs><linearGradient id="gCI4" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#c084fc"/><stop offset="1" stop-color="#7c3aed"/></linearGradient></defs></svg>CI/CD Pipelines</a>
    </div>
</aside>

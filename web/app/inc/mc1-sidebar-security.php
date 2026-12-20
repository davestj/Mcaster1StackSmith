<?php
/**
 * MC1 Cloud sidebar — Security section.
 * Include after header.php. Wrap page content in:
 * <div class="ec2-layout"> <?php include 'sidebar' ?> <main class="ec2-main">...</main> </div>
 */
$_sb = basename($_SERVER['SCRIPT_NAME'], '.php');
if (!function_exists('_sbActive')) { function _sbActive(string $page): string { global $_sb; return $_sb === $page ? ' active' : ''; } }
?>
<aside class="ec2-sidebar">
    <div class="ec2-sidebar-heading">Identity</div>
    <div class="ec2-sidebar-section">
        <a href="iam.php" class="ec2-sidebar-link<?= _sbActive('iam') ?>"><svg class="si" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4" fill="url(#gSec1)"/><path d="M4 20c0-4 3.6-7 8-7s8 3 8 7" fill="url(#gSec1)" opacity=".7"/><path d="M17 10l2 2 3-3" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><defs><linearGradient id="gSec1" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#f97316"/><stop offset="1" stop-color="#c2410c"/></linearGradient></defs></svg>IAM &amp; Active Directory</a>
    </div>
    <div class="ec2-sidebar-heading">Secrets</div>
    <div class="ec2-sidebar-section">
        <a href="credentials.php" class="ec2-sidebar-link<?= _sbActive('credentials') ?>"><svg class="si" viewBox="0 0 24 24"><rect x="5" y="10" width="14" height="10" rx="2" fill="url(#gSec2)"/><path d="M8 10V7a4 4 0 0 1 8 0v3" fill="none" stroke="url(#gSec2)" stroke-width="2"/><circle cx="12" cy="15" r="1.5" fill="#fff"/><line x1="12" y1="16.5" x2="12" y2="18" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/><defs><linearGradient id="gSec2" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#f97316"/><stop offset="1" stop-color="#c2410c"/></linearGradient></defs></svg>Credential Vault</a>
        <a href="security-kms.php" class="ec2-sidebar-link<?= _sbActive('security-kms') ?>"><svg class="si" viewBox="0 0 24 24"><circle cx="9" cy="14" r="5" fill="url(#gSec3)" opacity=".85"/><circle cx="9" cy="14" r="2" fill="#fff" opacity=".8"/><path d="M13 14h7" stroke="url(#gSec3)" stroke-width="2" stroke-linecap="round"/><path d="M17 14v-2M20 14v-2" stroke="url(#gSec3)" stroke-width="1.5" stroke-linecap="round"/><defs><linearGradient id="gSec3" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#f97316"/><stop offset="1" stop-color="#c2410c"/></linearGradient></defs></svg>Key Management (KMS)</a>
        <a href="key-pairs.php" class="ec2-sidebar-link<?= _sbActive('key-pairs') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M15 7h4v4M9 17H5v-4" fill="none" stroke="url(#gSec4)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 17L19 7" fill="none" stroke="url(#gSec4)" stroke-width="2" stroke-linecap="round"/><defs><linearGradient id="gSec4" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#f97316"/><stop offset="1" stop-color="#c2410c"/></linearGradient></defs></svg>Key Pairs</a>
        <a href="certificates.php" class="ec2-sidebar-link<?= _sbActive('certificates') ?>"><svg class="si" viewBox="0 0 24 24"><rect x="4" y="3" width="16" height="14" rx="2" fill="url(#gSec5)" opacity=".85"/><path d="M8 7h8M8 10h5" stroke="#fff" stroke-width="1.2" stroke-linecap="round"/><circle cx="12" cy="18" r="3" fill="url(#gSec5)"/><path d="M12 21v-2" stroke="url(#gSec5)" stroke-width="2" stroke-linecap="round"/><path d="M10 22l2-1 2 1" fill="none" stroke="url(#gSec5)" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><defs><linearGradient id="gSec5" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#f97316"/><stop offset="1" stop-color="#c2410c"/></linearGradient></defs></svg>Certificates</a>
    </div>
    <div class="ec2-sidebar-heading">Compliance</div>
    <div class="ec2-sidebar-section">
        <a href="vms-firewall.php" class="ec2-sidebar-link<?= _sbActive('vms-firewall') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M12 2L4 6v6c0 5.5 3.4 10.7 8 12 4.6-1.3 8-6.5 8-12V6l-8-4z" fill="url(#gSec6)"/><path d="M9 12l2 2 4-4" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><defs><linearGradient id="gSec6" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#f97316"/><stop offset="1" stop-color="#c2410c"/></linearGradient></defs></svg>Security Groups</a>
        <a href="audit.php" class="ec2-sidebar-link<?= _sbActive('audit') ?>"><svg class="si" viewBox="0 0 24 24"><rect x="5" y="2" width="14" height="20" rx="2" fill="url(#gSec7)" opacity=".85"/><path d="M9 7h6M9 10h6M9 13h4" stroke="#fff" stroke-width="1.2" stroke-linecap="round"/><circle cx="16" cy="17" r="2.5" fill="#fff" opacity=".7"/><path d="M18 19l1.5 1.5" stroke="#fff" stroke-width="1.2" stroke-linecap="round" opacity=".7"/><defs><linearGradient id="gSec7" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#f97316"/><stop offset="1" stop-color="#c2410c"/></linearGradient></defs></svg>Audit Trail</a>
    </div>
</aside>

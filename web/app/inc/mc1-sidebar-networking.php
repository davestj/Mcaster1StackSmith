<?php
/**
 * MC1 Cloud sidebar — Networking section.
 * Include after header.php. Wrap page content in:
 * <div class="ec2-layout"> <?php include 'sidebar' ?> <main class="ec2-main">...</main> </div>
 */
$_sb = basename($_SERVER['SCRIPT_NAME'], '.php');
if (!function_exists('_sbActive')) { function _sbActive(string $page): string { global $_sb; return $_sb === $page ? ' active' : ''; } }
?>
<aside class="ec2-sidebar">
    <div class="ec2-sidebar-heading">Network</div>
    <div class="ec2-sidebar-section">
        <a href="networking.php" class="ec2-sidebar-link<?= _sbActive('networking') ?>"><svg class="si" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="none" stroke="url(#gNet1)" stroke-width="2"/><ellipse cx="12" cy="12" rx="4" ry="9" fill="none" stroke="url(#gNet1)" stroke-width="1.5"/><line x1="3" y1="9" x2="21" y2="9" stroke="url(#gNet1)" stroke-width="1"/><line x1="3" y1="15" x2="21" y2="15" stroke="url(#gNet1)" stroke-width="1"/><defs><linearGradient id="gNet1" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs></svg>VPC &amp; Subnets</a>
        <a href="networking-routes.php" class="ec2-sidebar-link<?= _sbActive('networking-routes') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M4 12h6" stroke="url(#gNet2)" stroke-width="2" stroke-linecap="round"/><path d="M14 7h6" stroke="url(#gNet2)" stroke-width="2" stroke-linecap="round"/><path d="M14 17h6" stroke="url(#gNet2)" stroke-width="2" stroke-linecap="round"/><path d="M10 12l4-5M10 12l4 5" stroke="url(#gNet2)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><defs><linearGradient id="gNet2" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs></svg>MC1 Routes</a>
        <a href="loadbalancers.php" class="ec2-sidebar-link<?= _sbActive('loadbalancers') ?>"><svg class="si" viewBox="0 0 24 24"><circle cx="12" cy="5" r="3" fill="url(#gNet3)"/><circle cx="5" cy="19" r="3" fill="url(#gNet3)" opacity=".7"/><circle cx="19" cy="19" r="3" fill="url(#gNet3)" opacity=".7"/><line x1="12" y1="8" x2="5" y2="16" stroke="url(#gNet3)" stroke-width="1.5"/><line x1="12" y1="8" x2="19" y2="16" stroke="url(#gNet3)" stroke-width="1.5"/><defs><linearGradient id="gNet3" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs></svg>Load Balancers</a>
    </div>
    <div class="ec2-sidebar-heading">DNS</div>
    <div class="ec2-sidebar-section">
        <a href="dns.php" class="ec2-sidebar-link<?= _sbActive('dns') ?>"><svg class="si" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="none" stroke="url(#gNet4)" stroke-width="2"/><ellipse cx="12" cy="12" rx="4" ry="9" fill="none" stroke="url(#gNet4)" stroke-width="1.5"/><line x1="3" y1="12" x2="21" y2="12" stroke="url(#gNet4)" stroke-width="1.2"/><line x1="3" y1="8" x2="21" y2="8" stroke="url(#gNet4)" stroke-width=".8" opacity=".5"/><line x1="3" y1="16" x2="21" y2="16" stroke="url(#gNet4)" stroke-width=".8" opacity=".5"/><defs><linearGradient id="gNet4" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs></svg>DNS Zones</a>
        <a href="dns-health.php" class="ec2-sidebar-link<?= _sbActive('dns-health') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M3 12h3l3-6 4 12 3-6h5" fill="none" stroke="url(#gNet5)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><defs><linearGradient id="gNet5" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs></svg>DNS Health</a>
    </div>
    <div class="ec2-sidebar-heading">Infrastructure</div>
    <div class="ec2-sidebar-section">
        <a href="nginx.php" class="ec2-sidebar-link<?= _sbActive('nginx') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M12 2L4 6v6c0 5.5 3.4 10.7 8 12 4.6-1.3 8-6.5 8-12V6l-8-4z" fill="url(#gNet6)" opacity=".85"/><path d="M8 12h8M12 8v8" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round"/><defs><linearGradient id="gNet6" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs></svg>Reverse Proxy</a>
    </div>
</aside>

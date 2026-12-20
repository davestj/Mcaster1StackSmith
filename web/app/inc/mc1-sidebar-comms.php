<?php
/**
 * MC1 Cloud sidebar — Communications section.
 * Include after header.php. Wrap page content in:
 * <div class="ec2-layout"> <?php include 'sidebar' ?> <main class="ec2-main">...</main> </div>
 */
$_sb = basename($_SERVER['SCRIPT_NAME'], '.php');
if (!function_exists('_sbActive')) { function _sbActive(string $page): string { global $_sb; return $_sb === $page ? ' active' : ''; } }
?>
<aside class="ec2-sidebar">
    <div class="ec2-sidebar-heading">Homelab Mail</div>
    <div class="ec2-sidebar-section">
        <a href="mail.php" class="ec2-sidebar-link<?= _sbActive('mail') ?>"><svg class="si" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2" fill="url(#gCom1)" opacity=".85"/><path d="M3 7l9 5 9-5" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><defs><linearGradient id="gCom1" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#2dd4bf"/><stop offset="1" stop-color="#0d9488"/></linearGradient></defs></svg>Overview</a>
        <a href="mail-domains.php" class="ec2-sidebar-link<?= _sbActive('mail-domains') ?>"><svg class="si" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="none" stroke="#0d9488" stroke-width="1.8"/><line x1="3" y1="12" x2="21" y2="12" stroke="#0d9488" stroke-width="1.6"/><path d="M12 3a13 13 0 014 9 13 13 0 01-4 9 13 13 0 01-4-9 13 13 0 014-9z" fill="none" stroke="#0d9488" stroke-width="1.6"/></svg>Domains</a>
        <a href="mail-mailboxes.php" class="ec2-sidebar-link<?= _sbActive('mail-mailboxes') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M3 7l9 5 9-5v10a2 2 0 01-2 2H5a2 2 0 01-2-2V7z" fill="#2dd4bf" opacity=".85"/><circle cx="18" cy="6" r="3" fill="#0d9488"/></svg>Mailboxes</a>
        <a href="mail-aliases.php" class="ec2-sidebar-link<?= _sbActive('mail-aliases') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M5 12h10M11 8l4 4-4 4" stroke="#0d9488" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" fill="none"/><circle cx="19" cy="12" r="2" fill="#2dd4bf"/></svg>Aliases</a>
        <a href="mail-relay.php" class="ec2-sidebar-link<?= _sbActive('mail-relay') ?>"><svg class="si" viewBox="0 0 24 24"><rect x="3" y="9" width="6" height="6" rx="1" fill="#2dd4bf"/><rect x="15" y="9" width="6" height="6" rx="1" fill="#0d9488"/><line x1="9" y1="12" x2="15" y2="12" stroke="#64748b" stroke-width="1.6"/></svg>Relay &amp; Transport</a>
        <a href="mail-spam.php" class="ec2-sidebar-link<?= _sbActive('mail-spam') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M12 2L2 12l10 10 10-10L12 2z" fill="#fb7185" opacity=".85"/><path d="M9 9l6 6M15 9l-6 6" stroke="#fff" stroke-width="2" stroke-linecap="round"/></svg>Spam (Rspamd)</a>
        <a href="mail-queue.php" class="ec2-sidebar-link<?= _sbActive('mail-queue') ?>"><svg class="si" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="3" rx="1" fill="#2dd4bf"/><rect x="3" y="11" width="18" height="3" rx="1" fill="#14b8a6"/><rect x="3" y="17" width="18" height="3" rx="1" fill="#0d9488"/></svg>Queue</a>
        <a href="mail-logs.php" class="ec2-sidebar-link<?= _sbActive('mail-logs') ?>"><svg class="si" viewBox="0 0 24 24"><rect x="4" y="3" width="16" height="18" rx="1.5" fill="#0f172a"/><line x1="7" y1="8" x2="17" y2="8" stroke="#22d3ee" stroke-width="1.4"/><line x1="7" y1="12" x2="14" y2="12" stroke="#22d3ee" stroke-width="1.4"/><line x1="7" y1="16" x2="16" y2="16" stroke="#22d3ee" stroke-width="1.4"/></svg>Logs</a>
    </div>
    <div class="ec2-sidebar-heading">External Sync</div>
    <div class="ec2-sidebar-section">
        <a href="mail-fetch.php" class="ec2-sidebar-link<?= _sbActive('mail-fetch') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M3 12a9 9 0 0115-6.7l3-3v8h-8l3.2-3.2A6 6 0 006 12" fill="#0d9488" opacity=".85"/><path d="M21 12a9 9 0 01-15 6.7l-3 3v-8h8L7.8 17a6 6 0 0010.2-5" fill="#2dd4bf" opacity=".85"/></svg>Fetch / IMAP Sync</a>
    </div>

    <div class="ec2-sidebar-heading">Cloud Mail</div>
    <div class="ec2-sidebar-section">
        <a href="cloud-mail.php" class="ec2-sidebar-link<?= _sbActive('cloud-mail') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M6 16a4 4 0 010-8 5 5 0 019.58-1.5A4.5 4.5 0 0119 17H6z" fill="#60a5fa" opacity=".85"/></svg>US-East Mail</a>
    </div>
    <div class="ec2-sidebar-heading">Notifications</div>
    <div class="ec2-sidebar-section">
        <a href="mc1-notify.php" class="ec2-sidebar-link<?= _sbActive('mc1-notify') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M12 3a6 6 0 0 0-6 6v4l-2 3h16l-2-3V9a6 6 0 0 0-6-6z" fill="url(#gCom2)" opacity=".85"/><circle cx="12" cy="20" r="2" fill="url(#gCom2)"/><circle cx="17" cy="5" r="3" fill="#fff" opacity=".7"/><defs><linearGradient id="gCom2" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#2dd4bf"/><stop offset="1" stop-color="#0d9488"/></linearGradient></defs></svg>MC1 Notify</a>
        <a href="alerts.php" class="ec2-sidebar-link<?= _sbActive('alerts') ?>"><svg class="si" viewBox="0 0 24 24"><path d="M12 3L2 20h20L12 3z" fill="url(#gCom3)" opacity=".85"/><line x1="12" y1="9" x2="12" y2="14" stroke="#fff" stroke-width="2" stroke-linecap="round"/><circle cx="12" cy="17" r="1.2" fill="#fff"/><defs><linearGradient id="gCom3" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#2dd4bf"/><stop offset="1" stop-color="#0d9488"/></linearGradient></defs></svg>Alerts &amp; Policies</a>
    </div>
</aside>

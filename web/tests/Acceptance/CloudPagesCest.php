<?php

namespace StackSmith\Tests\Acceptance;

use StackSmith\Support\AcceptanceTester;

/**
 * E2E tests for all StackSmith Public Cloud pages.
 * Tests page loading, tab rendering, data display, and form presence.
 *
 * Run: vendor/bin/codecept run Acceptance CloudPagesCest
 */
class CloudPagesCest
{
    public function _before(AcceptanceTester $I): void
    {
        $I->loginAsAdmin();
    }

    // ─── Login ───

    public function loginWorks(AcceptanceTester $I): void
    {
        $I->amOnPage('/dashboard.php');
        $I->seeResponseCodeIs(200);
        $I->see('StackSmith');
    }

    // ─── Cloud Servers ───

    public function cloudServersLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-servers.php');
        $I->seeResponseCodeIs(200);
        $I->see('Cloud Servers');
        $I->see('US-West');
        $I->see('US-East');
        $I->see('15.204.91.208');
        $I->see('135.148.27.174');
    }

    // ─── Cloud DNS ───

    public function cloudDnsLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-dns.php');
        $I->seeResponseCodeIs(200);
        $I->see('Public DNS');
    }

    public function cloudDnsShowsZones(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-dns.php');
        $I->see('mcaster1.net');
    }

    public function cloudDnsHasTabs(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-dns.php');
        $I->see('Dashboard');
        $I->see('Zones');
        $I->see('Zone Editor');
    }

    // ─── Cloud Sites ───

    public function cloudSitesLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-sites.php');
        $I->seeResponseCodeIs(200);
        $I->see('Websites');
    }

    public function cloudSitesHasTabs(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-sites.php');
        $I->see('Sites Overview');
        $I->see('Create Site');
        $I->see('Config Editor');
        $I->see('SSL');
    }

    // ─── Cloud SSL ───

    public function cloudSslLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-ssl.php');
        $I->seeResponseCodeIs(200);
        $I->see('SSL');
    }

    // ─── Cloud Deploy ───

    public function cloudDeployLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-deploy.php');
        $I->seeResponseCodeIs(200);
        $I->see('Deployments');
        $I->see('Ansible');
    }

    // ─── Cloud Mail ───

    public function cloudMailLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-mail.php');
        $I->seeResponseCodeIs(200);
        $I->see('Cloud Mail');
    }

    public function cloudMailHasAllTabs(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-mail.php');
        $I->see('Dashboard');
        $I->see('Domains');
        $I->see('Mailboxes');
        $I->see('Aliases');
        $I->see('Queue');
        $I->see('Settings');
        $I->see('DKIM');
    }

    public function cloudMailShowsServices(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-mail.php');
        $I->see('Postfix');
        $I->see('Dovecot');
        $I->see('Rspamd');
    }

    public function cloudMailShowsDomains(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-mail.php');
        $I->see('mcaster1.net');
        $I->see('audiorealm.net');
    }

    public function cloudMailShowsMailboxes(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-mail.php');
        $I->see('dstjohn@mcaster1.net');
    }

    public function cloudMailHasCreateMailboxButton(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-mail.php');
        $I->see('Create Mailbox');
    }

    // ─── Cloud Containers ───

    public function cloudContainersLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-containers.php');
        $I->seeResponseCodeIs(200);
        $I->see('Cloud Containers');
    }

    public function cloudContainersHasTabs(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-containers.php');
        $I->see('Containers');
        $I->see('Images');
        $I->see('Run Container');
        $I->see('Networks');
        $I->see('Volumes');
    }

    // ─── Cloud DB ───

    public function cloudDbLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-db.php');
        $I->seeResponseCodeIs(200);
        $I->see('Cloud Database');
    }

    public function cloudDbHasTabs(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-db.php');
        $I->see('Overview');
        $I->see('Databases');
        $I->see('SQL Workspace');
        $I->see('Users');
        $I->see('Replication');
        $I->see('Backups');
    }

    public function cloudDbShowsDatabases(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-db.php');
        $I->see('MariaDB');
    }

    // ─── Cloud Monitoring ───

    public function cloudMonitoringLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-monitoring.php');
        $I->seeResponseCodeIs(200);
        $I->see('Cloud Monitoring');
        $I->see('US-West');
        $I->see('US-East');
    }

    // ─── Home Lab Pages Still Work ───

    public function dashboardLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/dashboard.php');
        $I->seeResponseCodeIs(200);
        $I->see('StackSmith');
    }

    public function vmsPageLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/vms.php');
        $I->seeResponseCodeIs(200);
        $I->see('Instances');
    }

    // ─── No Broken Pages (PHP errors) ───

    public function cloudMailNoPhpErrors(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-mail.php');
        $I->dontSee('Fatal error');
        $I->dontSee('Parse error');
        $I->dontSee('Warning:');
        $I->dontSee('Notice:');
    }

    public function cloudDnsNoPhpErrors(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-dns.php');
        $I->dontSee('Fatal error');
        $I->dontSee('Parse error');
        $I->dontSee('Warning:');
    }

    public function cloudSitesNoPhpErrors(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-sites.php');
        $I->dontSee('Fatal error');
        $I->dontSee('Parse error');
        $I->dontSee('Warning:');
    }

    public function cloudContainersNoPhpErrors(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-containers.php');
        $I->dontSee('Fatal error');
        $I->dontSee('Parse error');
        $I->dontSee('Warning:');
    }

    public function cloudDbNoPhpErrors(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-db.php');
        $I->dontSee('Fatal error');
        $I->dontSee('Parse error');
        $I->dontSee('Warning:');
    }

    // ─── Mode Selector ───

    public function modeSelectorExists(AcceptanceTester $I): void
    {
        $I->amOnPage('/dashboard.php');
        $I->see('Home Lab');
    }

    // ─── Header Navigation ───

    public function cloudModeHasAllTabs(AcceptanceTester $I): void
    {
        $I->setCookie('SS_MODE', 'cloud');
        $I->amOnPage('/cloud-servers.php');
        $I->see('Servers');
        $I->see('DNS');
        $I->see('Sites');
        $I->see('SSL');
        $I->see('Containers');
        $I->see('Database');
        $I->see('Deployments');
        $I->see('Mail');
        $I->see('Monitoring');
    }

    // ─── Fixed Homelab Pages ───

    public function networksPageLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/networks.php');
        $I->seeResponseCodeIs(200);
        $I->see('Networks');
        $I->see('Podman Networks');
        $I->dontSee('Fatal error');
    }

    public function composePageLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/compose.php');
        $I->seeResponseCodeIs(200);
        $I->see('Compose');
        $I->see('Stacks');
        $I->dontSee('Fatal error');
    }

    public function volumesPageLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/volumes.php');
        $I->seeResponseCodeIs(200);
        $I->see('Block Storage');
        $I->see('Podman Volumes');
        $I->dontSee('Fatal error');
    }

    public function networksHasSidebar(AcceptanceTester $I): void
    {
        $I->amOnPage('/networks.php');
        $I->seeElement('.ec2-sidebar');
    }

    public function composeHasSidebar(AcceptanceTester $I): void
    {
        $I->amOnPage('/compose.php');
        $I->seeElement('.ec2-sidebar');
    }

    public function volumesHasSidebar(AcceptanceTester $I): void
    {
        $I->amOnPage('/volumes.php');
        $I->seeElement('.ec2-sidebar');
    }
}

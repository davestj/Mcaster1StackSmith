<?php

namespace StackSmith\Tests\Acceptance;

use StackSmith\Support\AcceptanceTester;

/**
 * E2E tests for the BIND9 management UI scaffolded under /bind-*.php.
 *
 * These cover Phase 1 scaffolding (every page renders + sidebar present +
 * hub link from /cloud-dns.php works) plus Phase 2 wiring on the zones,
 * zone-editor, config-editor pages.
 *
 * Run: vendor/bin/codecept run Acceptance BindPagesCest
 */
class BindPagesCest
{
    public function _before(AcceptanceTester $I): void
    {
        $I->loginAsAdmin();
    }

    // ─── Hub: /cloud-dns.php now shows BIND card grid ───

    public function cloudDnsHubShowsBindCards(AcceptanceTester $I): void
    {
        $I->amOnPage('/cloud-dns.php');
        $I->seeResponseCodeIs(200);
        $I->see('BIND9 Management');
        $I->see('Zones');
        $I->see('Zone Editor');
        $I->see('Config Editor');
        $I->see('New Zone Wizard');
        $I->see('TSIG Keys');
        $I->see('DNSSEC');
        $I->see('Secondary (ns1)');
        $I->see('Logs');
        $I->see('Query Stats');
        $I->see('Health');
    }

    // ─── 11 BIND pages — each loads with a 200 and the right title ───

    public function bindZonesLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/bind-zones.php');
        $I->seeResponseCodeIs(200);
        $I->see('BIND Zones');
        $I->dontSee('Fatal error');
        $I->dontSee('Parse error');
    }

    public function bindZoneEditorLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/bind-zone-editor.php?zone=mcaster1.net');
        $I->seeResponseCodeIs(200);
        $I->see('Zone File Editor');
        $I->see('Validate');
        $I->see('Save + Bump + Reload');
        $I->dontSee('Fatal error');
    }

    public function bindConfigEditorLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/bind-config-editor.php');
        $I->seeResponseCodeIs(200);
        $I->see('BIND Config Editor');
        $I->see('named-checkconf');
        $I->dontSee('Fatal error');
    }

    public function bindZoneNewLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/bind-zone-new.php');
        $I->seeResponseCodeIs(200);
        $I->see('New BIND Zone');
        $I->see('Apex A Record');
        $I->see('Generate DKIM');
        $I->dontSee('Fatal error');
    }

    public function bindTsigKeysLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/bind-tsig-keys.php');
        $I->seeResponseCodeIs(200);
        $I->see('TSIG Keys');
        $I->dontSee('Fatal error');
    }

    public function bindDnssecLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/bind-dnssec.php');
        $I->seeResponseCodeIs(200);
        $I->see('DNSSEC');
        $I->dontSee('Fatal error');
    }

    public function bindLoggingLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/bind-logging.php');
        $I->seeResponseCodeIs(200);
        $I->see('BIND Logs');
        $I->see('Live (5s)');
        $I->dontSee('Fatal error');
    }

    public function bindQueryStatsLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/bind-query-stats.php');
        $I->seeResponseCodeIs(200);
        $I->see('Query Statistics');
        $I->see('Query Types');
        $I->see('Response Codes');
        $I->dontSee('Fatal error');
    }

    public function bindHealthLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/bind-health.php');
        $I->seeResponseCodeIs(200);
        $I->see('BIND Health');
        $I->see('Per-Zone Serial Drift');
        $I->dontSee('Fatal error');
    }

    public function bindSecondaryLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/bind-secondary.php');
        $I->seeResponseCodeIs(200);
        $I->see('Secondary (ns1)');
        $I->dontSee('Fatal error');
    }

    // ─── Path-traversal guard on bind-config-editor.php ───
    //
    // Posting an ajax_action=save with a path outside /etc/bind/ MUST be
    // rejected without ever calling the agent.

    public function bindConfigEditorRejectsBadPath(AcceptanceTester $I): void
    {
        $I->sendPost('/bind-config-editor.php', [
            'ajax_action' => 'save',
            'path'        => '/etc/passwd',
            'content'     => 'malicious',
        ]);
        $I->seeResponseContains('invalid path');
    }

    public function bindZoneEditorRejectsBadZone(AcceptanceTester $I): void
    {
        $I->sendPost('/bind-zone-editor.php', [
            'ajax_action' => 'load',
            'zone'        => '../etc/passwd',
        ]);
        $I->seeResponseContains('invalid zone');
    }

    public function bindConfigEditorRefusesTSIGKeyWrites(AcceptanceTester $I): void
    {
        $I->sendPost('/bind-config-editor.php', [
            'ajax_action' => 'save',
            'path'        => '/etc/bind/mcaster1-xfr.key',
            'content'     => 'rotate-attempt',
        ]);
        $I->seeResponseContains('TSIG key');
    }

    // ─── No PHP errors on any BIND page ───

    public function bindAllNoPhpErrors(AcceptanceTester $I): void
    {
        $pages = [
            '/bind-zones.php',
            '/bind-zone-editor.php',
            '/bind-config-editor.php',
            '/bind-zone-new.php',
            '/bind-tsig-keys.php',
            '/bind-dnssec.php',
            '/bind-logging.php',
            '/bind-query-stats.php',
            '/bind-health.php',
            '/bind-secondary.php',
        ];
        foreach ($pages as $p) {
            $I->amOnPage($p);
            $I->dontSee('Fatal error');
            $I->dontSee('Parse error');
            $I->dontSee('Warning:');
        }
    }
}

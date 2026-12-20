<?php

namespace StackSmith\Tests\Support\Helper;

use Codeception\Module;

class Login extends Module
{
    public function loginAsAdmin(): void
    {
        /** @var \Codeception\Module\PhpBrowser $browser */
        $browser = $this->getModule('PhpBrowser');
        $browser->amOnPage('/login.php');
        $browser->fillField('username', 'dstjohn');
        $browser->fillField('password', 'changeme123');
        $browser->click('Sign In');
    }
}

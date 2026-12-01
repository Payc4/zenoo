<?php

namespace App\Tests\Unit;

use App\Service\SiteUrl;
use PHPUnit\Framework\TestCase;

final class SiteUrlTest extends TestCase
{
    public function testEachLanguageGetsItsAddress(): void
    {
        $sites = new SiteUrl('https://app.zenoo.lt/', 'https://app.zenoo.com/');
        $this->assertSame('https://app.zenoo.lt', $sites->for('lt'));
        foreach (['en', 'uk', 'pl', null] as $l) {
            $this->assertSame('https://app.zenoo.com', $sites->for($l));
        }

        $props = ['dashboard_url' => 'https://app.zenoo.lt/dashboard', 'copy_site' => 'app.zenoo.lt', 'n' => 3, 'list' => ['https://app.zenoo.lt/quiz/']];
        $this->assertSame(
            ['dashboard_url' => 'https://app.zenoo.com/dashboard', 'copy_site' => 'app.zenoo.com', 'n' => 3, 'list' => ['https://app.zenoo.com/quiz/']],
            $sites->rebase($props, 'en'),
        );
        $this->assertSame($props, $sites->rebase($props, 'lt'));
    }

    public function testLinksFromTheEnglishAddressGoBackToTheLithuanianOne(): void
    {
        // A Lithuanian member asking for a reset link while on app.myzenoo.com: the link still opens
        // on app.zenoo.lt, in Lithuanian.
        $sites = new SiteUrl('https://app.zenoo.lt', 'https://app.myzenoo.com');
        $this->assertSame(
            ['reset_link' => 'https://app.zenoo.lt/reset-password/abc', 'note' => 'app.zenoo.lt/login', 'other' => 'https://myapp.myzenoo.com.example/x'],
            $sites->rebase(['reset_link' => 'https://app.myzenoo.com/reset-password/abc', 'note' => 'app.myzenoo.com/login', 'other' => 'https://myapp.myzenoo.com.example/x'], 'lt'),
        );
        $this->assertSame('http://app.zenoo.lt/x', str_replace('https', 'http', $sites->rebase('http://APP.MYZENOO.COM/x', 'lt')));
    }

    public function testWithoutAnEnglishAddressEveryoneGetsTheMainOne(): void
    {
        $sites = new SiteUrl('https://app.zenoo.lt', null);
        $this->assertSame('https://app.zenoo.lt', $sites->for('en'));
        $this->assertSame(['u' => 'https://app.zenoo.lt/x'], $sites->rebase(['u' => 'https://app.zenoo.lt/x'], 'en'));
    }
}

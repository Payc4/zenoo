<?php

namespace App\Tests\Functional;

use App\Tests\Support\FakeStripe;

class PagesTest extends AppTestCase
{
    /** @dataProvider publicPages */
    public function testPublicPagesLoad(string $path): void
    {
        $this->createProduct();
        $this->client->request('GET', $path);
        $this->assertResponseIsSuccessful();
    }

    public static function publicPages(): iterable
    {
        foreach (['/', '/shop', '/shop/test-product', '/login', '/register', '/forgot-password', '/privacy-policy', '/quiz/', '/health'] as $p) {
            yield $p => [$p];
        }
    }

    public function testQuizPageSendsToKlaviyo(): void
    {
        $crawler = $this->client->request('GET', '/quiz/');
        $script = $crawler->filter('script')->reduce(fn ($s) => str_contains($s->text(), 'ZQ_CONFIG'))->first()->text();
        $this->assertStringContainsString('"sendToKlaviyo":true', $script);
        $this->assertStringContainsString('"klaviyoCompanyId":"SVCcfJ"', $script);
        $this->assertStringContainsString('"klaviyoListId":"Xubzza"', $script);
        $this->assertSelectorExists('script[src^="/quiz/app.js?v="]');
        $this->assertCount(0, FakeStripe::$requests);
    }

    public function testQuizScoringAndStylesMatchTheHandoff(): void
    {
        // styles.css is the ZENOO handoff copy with its fonts served from the site (M8, no Google Fonts); scoring.js was changed on purpose for the
        // 20 Nov 2026 test report (feeding plan follows body shape, puppy growth, score caps: thresholds
        // to be signed off by a vet). styles.css changed on purpose on 1 Dec 2026 (the screen fades in only for a
        // new question, not on every answer tap) and 4 Dec 2026 (the note under the breed list). The hashes guard against silent edits: update them with any
        // deliberate change. app.js and content.*.js are changed on purpose all the time.
        $expected = [
            'scoring.js' => '1ff6047e83705e0364ef928ee1a2e28461b385e67e5333fd2e31be1126470d53',
            'styles.css' => '2362084a2c766f3d89bf7d7e95af40c41a27b77154ea857d1d67d471316fe327',
        ];
        foreach ($expected as $file => $hash) {
            $this->assertSame($hash, hash_file('sha256', dirname(__DIR__, 2) . '/public/quiz/' . $file), $file . ' differs from the handoff copy');
        }
    }

    public function testLoggedInHomeIsTheDashboard(): void
    {
        $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('section.home-hero');

        $this->client->loginUser($this->createUser());
        $this->client->request('GET', '/');
        $this->assertResponseRedirects('/dashboard');
        $crawler = $this->client->request('GET', '/dashboard');
        $this->assertSame('/dashboard', $crawler->filter('a.brand')->attr('href'));
    }

    public function testQuizUsesTheAppsPrivacyPageAndSkipsTheGateWhenLoggedIn(): void
    {
        $config = function (): array {
            $html = $this->client->request('GET', '/quiz/')->html();
            preg_match('/window\.ZQ_CONFIG = (\{.*?\});/s', $html, $m);
            return json_decode($m[1], true);
        };
        $cfg = $config();
        $this->assertStringEndsWith('/privacy-policy', $cfg['privacyUrl']);
        $this->assertNull($cfg['user']);

        $this->client->loginUser($this->createUser());
        $this->assertSame('maria@example.com', $config()['user']['email']);
        // The email step is skipped for them, and the opt-in is unticked by default.
        $app = (string) file_get_contents(dirname(__DIR__, 2) . '/public/quiz/app.js');
        $this->assertMatchesRegularExpression("/{ id: 'gate',[^}]*when: \(\) => !CFG.user/", $app);
        $this->assertStringContainsString("data-check=\"marketing\" \${a.marketing ? 'checked' : ''}", $app);
        $this->assertStringContainsString('p.marketing && klaviyo(\'subscriptions\'', $app);
    }

    public function testUnknownPageIs404(): void
    {
        $this->client->request('GET', '/no-such-page');
        $this->assertResponseStatusCodeSame(404);
    }
}

<?php

namespace App\Tests\Functional;

use App\Tests\Support\FakeStripe;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every email is in the member's language, with links to their own address, whichever address
 * they signed up on: app.zenoo.lt (Lithuanian by default) or app.myzenoo.com (English by default),
 * with or without a ?lang= link. Lithuanian members get app.zenoo.lt links, everyone else
 * app.myzenoo.com links.
 */
class EmailLanguageTest extends AppTestCase
{
    private const LT = 'app.zenoo.lt';
    private const COM = 'app.myzenoo.com';
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['EMAIL_DELIVERY' => 'klaviyo', 'APP_URL' => 'https://' . self::LT, 'APP_URL_EN' => 'https://' . self::COM] as $k => $v) {
            $this->saved[$k] = [$_SERVER[$k] ?? null, $_ENV[$k] ?? null];
            $_SERVER[$k] = $_ENV[$k] = $v;
        }
        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $k => [$server, $env]) {
            if ($server === null) { unset($_SERVER[$k]); } else { $_SERVER[$k] = $server; }
            if ($env === null) { unset($_ENV[$k]); } else { $_ENV[$k] = $env; }
        }
        parent::tearDown();
    }

    /** [host, ?lang= or null, expected language] */
    public static function signups(): iterable
    {
        foreach ([self::LT => 'lt', self::COM => 'en'] as $host => $default) {
            yield "$host, no lang" => [$host, null, $default];
            foreach (['en', 'lt', 'uk', 'pl'] as $l) {
                yield "$host ?lang=$l" => [$host, $l, $l];
            }
        }
    }

    /** @dataProvider signups */
    public function testWelcomeEmailAfterRegistering(string $host, ?string $lang, string $expected): void
    {
        $crawler = $this->get($host, '/register', $lang);
        $this->assertSelectorExists("html[lang=$expected]");
        $this->client->submit($crawler->filter('form[name=registration_form]')->form([
            'registration_form[firstName]' => 'Ona',
            'registration_form[email]' => 'ona@example.com',
            'registration_form[plainPassword]' => 'Password123',
            'registration_form[agreeTerms]' => '1',
        ]));
        $this->assertResponseRedirects();

        $e = $this->event('ZENOO Welcome');
        $this->assertInLanguage($e, $expected, 'Welcome to ZENOO');
        $this->assertLinksTo($e, $expected, ['site_url', 'dashboard_url']);
    }

    /** @dataProvider signups */
    public function testQuizEmail(string $host, ?string $lang, string $expected): void
    {
        $this->get($host, '/quiz/', $lang);
        preg_match('/window\.ZQ_CONFIG = (\{.*?\});/s', $this->client->getResponse()->getContent(), $m);
        $cfg = json_decode($m[1], true);
        $this->assertSame($expected, $cfg['locale'], 'the quiz page sends this language');
        $this->client->request('POST', 'https://' . $host . '/quiz/submit', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $cfg['accountToken'], 'HTTPS' => 'on'],
            json_encode(['email' => 'ona@example.com', 'first_name' => 'Ona', 'locale' => $cfg['locale'], 'properties' => QuizAccountTest::result()]));
        $this->assertSame('sent', json_decode($this->client->getResponse()->getContent(), true)['status'] ?? null);

        $e = $this->event('ZENOO Quiz Confirmation');
        $this->assertInLanguage($e, $expected, 'Confirm your email to see %dog%’s dashboard', ['%dog%' => 'Bella']);
        $this->assertLinksTo($e, $expected, ['site_url', 'confirm_link']);
    }

    /** The account's language wins, even when the request comes from the other address. */
    public function testPasswordResetFollowsTheAccountNotTheAddress(): void
    {
        foreach (['en' => self::LT, 'lt' => self::COM, 'uk' => self::LT, 'pl' => self::COM] as $l => $host) {
            $this->em->persist($this->createUser("$l@example.com")->setLocale($l));
            $this->em->flush();
            FakeStripe::$klaviyo = [];
            $crawler = $this->get($host, '/forgot-password', null);
            $this->client->submit($crawler->filter('form')->reduce(fn ($f) => $f->filter('input[name=email]')->count() > 0)->form(['email' => "$l@example.com"]));

            $e = $this->event('ZENOO Password Reset');
            $this->assertInLanguage($e, $l, 'Reset your ZENOO password');
            $this->assertLinksTo($e, $l, ['site_url', 'reset_link']);
        }
    }

    /** All nine emails (the admin "send test emails" page builds each one), in each language. */
    public function testEveryEmailTypeInEveryLanguage(): void
    {
        $admin = $this->createUser('admin@example.com', 'Password123', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);
        foreach (['en', 'lt', 'uk', 'pl'] as $l) {
            FakeStripe::$klaviyo = [];
            $crawler = $this->client->request('GET', 'https://' . self::COM . '/admin/email-test', [], [], ['HTTPS' => 'on']);
            $this->client->submit($crawler->filter('form')->reduce(fn ($f) => $f->filter('[name=locale]')->count() > 0)->form(['locale' => $l]));
            $events = array_values(array_filter(array_map(
                fn ($c) => str_ends_with($c['url'], '/api/events/') ? json_decode($c['body'], true)['data']['attributes'] : null,
                FakeStripe::$klaviyo,
            )));
            $this->assertCount(9, $events, "nine emails in $l");
            foreach ($events as $a) {
                $p = $a['properties'];
                // The coach check-in quotes the member's own question, which the sample has in English.
                unset($p['question'], $p['copy_question']);
                $this->assertInLanguage($p, $l, null);
                $this->assertLinksTo($p, $l, ['site_url']);
            }
        }
    }

    private function get(string $host, string $path, ?string $lang): \Symfony\Component\DomCrawler\Crawler
    {
        $this->client->getCookieJar()->clear();
        FakeStripe::$klaviyo = [];

        return $this->client->request('GET', 'https://' . $host . $path . ($lang ? "?lang=$lang" : ''), [], [], ['HTTPS' => 'on']);
    }

    private function event(string $metric): array
    {
        $events = array_values(array_filter(array_map(
            fn ($c) => str_ends_with($c['url'], '/api/events/') ? json_decode($c['body'], true)['data']['attributes'] : null,
            FakeStripe::$klaviyo,
        )));
        $events = array_values(array_filter($events, fn ($a) => $a['metric']['data']['attributes']['name'] === $metric));
        $this->assertCount(1, $events, "one $metric event");

        return $events[0]['properties'];
    }

    private function assertInLanguage(array $p, string $l, ?string $subject, array $params = []): void
    {
        $t = static::getContainer()->get(TranslatorInterface::class);
        $this->assertSame($l, $p['locale']);
        if ($subject !== null) {
            $this->assertSame($t->trans($subject, $params, null, $l), $p['subject']);
        }
        $copy = array_filter($p, fn ($v, $k) => str_starts_with($k, 'copy_') && \is_string($v), ARRAY_FILTER_USE_BOTH);
        $this->assertNotEmpty($copy, 'the email text travels with the event');
        foreach ($copy + ['subject' => $p['subject']] as $k => $v) {
            if ($l === 'en') {
                $this->assertDoesNotMatchRegularExpression('/[ąčęėįšųūž]|[а-яіїє]/iu', $v, "$k is English");
            } else {
                $this->assertDoesNotMatchRegularExpression('/\b(the|your|you|with|and|password|email|welcome)\b/i', strip_tags(preg_replace('/\S+@\S+|https?:\S+/', '', $v)), "$k is in $l: $v");
            }
        }
    }

    private function assertLinksTo(array $p, string $l, array $keys): void
    {
        $site = 'https://' . ($l === 'lt' ? self::LT : self::COM);
        foreach ($keys as $k) {
            $this->assertStringStartsWith($site, (string) $p[$k], "$k for $l");
        }
        $other = $l === 'lt' ? self::COM : self::LT;
        $this->assertStringNotContainsString($other, json_encode($p, JSON_UNESCAPED_SLASHES), "no $other links for $l");
    }
}

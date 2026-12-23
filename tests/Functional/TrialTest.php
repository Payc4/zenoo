<?php

namespace App\Tests\Functional;

use App\Entity\QuizSubmission;
use App\Entity\User;
use App\Tests\Support\FakeStripe;

/** The free trial: the score is free, the rest opens with a month's trial through Stripe. */
final class TrialTest extends AppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['SUBSCRIPTION_PRICE_EUR'] = $_ENV['SUBSCRIPTION_PRICE_EUR'] = '9.99';
        $_SERVER['TRIAL_BADGE_UNTIL'] = $_ENV['TRIAL_BADGE_UNTIL'] = '2099-12-31';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SUBSCRIPTION_PRICE_EUR'], $_ENV['SUBSCRIPTION_PRICE_EUR'], $_SERVER['TRIAL_BADGE_UNTIL'], $_ENV['TRIAL_BADGE_UNTIL'], $_SERVER['PAYWALL'], $_ENV['PAYWALL']);
        unset($_SERVER['SUBSCRIPTION_TAX_RATE_ID'], $_ENV['SUBSCRIPTION_TAX_RATE_ID'], $_SERVER['STRIPE_AUTOMATIC_TAX'], $_ENV['STRIPE_AUTOMATIC_TAX']);
        unset($_SERVER['SUBSCRIPTION_PRICE_ID'], $_ENV['SUBSCRIPTION_PRICE_ID'], $_SERVER['SUBSCRIPTION_PRICE_ID_USD'], $_ENV['SUBSCRIPTION_PRICE_ID_USD']);
        unset($_SERVER['FREE_TRIAL_HOSTS'], $_ENV['FREE_TRIAL_HOSTS'], $_SERVER['FREE_TRIAL_DAYS'], $_ENV['FREE_TRIAL_DAYS']);
        unset($_SERVER['SUBSCRIPTION_COUPON_ID'], $_ENV['SUBSCRIPTION_COUPON_ID'], $_SERVER['SUBSCRIPTION_COUPON_ID_USD'], $_ENV['SUBSCRIPTION_COUPON_ID_USD'], $_SERVER['SUBSCRIPTION_PRICE_USD'], $_ENV['SUBSCRIPTION_PRICE_USD']);
        parent::tearDown();
    }

    private function member(): User
    {
        $user = $this->createUser();
        $this->createDog($user);
        $this->em->flush();
        $this->client->loginUser($user);
        return $user;
    }

    private function subscription(string $status, string $userId = '', int $end = 0): array
    {
        return FakeStripe::$subscriptions['sub_test_1'] = [
            'id' => 'sub_test_1', 'object' => 'subscription', 'status' => $status, 'customer' => 'cus_test_1',
            'trial_end' => $end ?: time() + 30 * 86400, 'current_period_end' => $end ?: time() + 30 * 86400,
            'metadata' => $userId !== '' ? ['user_id' => $userId] : [],
        ];
    }

    public function testWithoutAPriceThePaywallStaysOff(): void
    {
        unset($_SERVER['SUBSCRIPTION_PRICE_EUR'], $_ENV['SUBSCRIPTION_PRICE_EUR']);
        $this->member();
        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
    }

    public function testAMemberWithoutATrialSeesTheScoreAndTheOffer(): void
    {
        $this->member();
        foreach (['/dashboard', '/dashboard/dog', '/chat', '/courses'] as $path) {
            $this->client->request('GET', $path);
            $this->assertResponseRedirects('/trial', null, $path);
        }
        $this->client->request('GET', '/trial');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.today-score__ring', '52');
        // First screen: what's inside, then the plan card with the price, per day and the first charge date.
        $this->assertSelectorTextContains('.trial-inside', 'Personal AI coach built with vets');
        $this->assertSelectorTextContains('.trial-inside', 'Interactive lessons on health and wellness');
        $this->assertSelectorTextContains('.trial-inside', 'Recommendations for a longer, healthier life');
        $this->assertSelectorTextContains('.plan-opt__ribbon', '30 days free');
        $this->assertSelectorTextContains('.plan-opt', 'Then €9.99 a month');
        $this->assertSelectorTextContains('.plan-opt__price', '€0.33');
        $this->assertSelectorTextContains('.plan-note', 'Nothing to pay today. Your first payment of €9.99 is on '
            . (new \IntlDateFormatter('en', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE))->format(new \DateTimeImmutable('+30 days')));
        $this->assertSelectorTextContains('.trust', 'Cancel any time');
        $this->assertSelectorExists('.trust img[alt="Mastercard"]');
        $this->assertSelectorExists('.trust img[alt="Maestro"]');
        // Every "Start free trial" button starts the trial (the top one used to be a link to nowhere).
        $this->assertSelectorCount(2, 'form[action="/trial/start"] button[type=submit]');
        $this->assertSelectorNotExists('a[href="#plan"]');
        // A dog without a photo of its own or of its breed gets the quiz's photo for its size.
        $this->assertSelectorExists('.nowgoal__img[src^="/quiz/assets/photos/"]');
        // Sample reviews are for admins only until real ones are added.
        $this->assertSelectorNotExists('.trial-reviews');

        // The quiz, the account and logging out stay open; the coach answers XHR with 402.
        $this->client->request('GET', '/account');
        $this->assertResponseIsSuccessful();
        $this->client->request('POST', '/chat/send', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $this->assertResponseStatusCodeSame(402);
    }

    public function testStartingTheTrialOpensTheApp(): void
    {
        $user = $this->member();
        $crawler = $this->client->request('GET', '/trial');
        $this->client->submit($crawler->selectButton('Start free trial')->form());
        $this->assertResponseRedirects();
        $this->assertStringStartsWith('https://checkout.stripe.com/', $this->client->getResponse()->headers->get('Location'));
        $p = FakeStripe::lastCheckoutParams();
        $this->assertSame('subscription', $p['mode']);
        $this->assertSame('30', $p['subscription_data']['trial_period_days']);
        $this->assertSame('999', $p['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('month', $p['line_items'][0]['price_data']['recurring']['interval']);
        $this->assertSame((string) $user->getId(), $p['metadata']['user_id']);
        $this->assertSame('maria@example.com', $p['customer_email']);

        FakeStripe::$sessions['cs_test_trial'] = ['id' => 'cs_test_trial', 'mode' => 'subscription', 'status' => 'complete', 'subscription' => 'sub_test_1', 'metadata' => ['user_id' => (string) $user->getId()]];
        $this->subscription('trialing', (string) $user->getId());
        $this->client->request('GET', '/trial/done?session_id=cs_test_trial');
        $this->assertResponseRedirects('/dashboard');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Your free trial has started');

        // Account: the plan and Stripe's billing page.
        $crawler = $this->client->request('GET', '/account');
        $this->assertSelectorTextContains('#plan', 'Free trial until');
        $this->client->submit($crawler->selectButton('Manage billing')->form());
        $this->assertResponseRedirects('https://billing.stripe.com/p/session/test_1');
    }

    /** The front page's prices come from the same offer as the checkout: the deal, or the free month. */
    public function testTheFrontPageSaysTheCurrentDeal(): void
    {
        $_SERVER['SUBSCRIPTION_PRICE_EUR'] = $_ENV['SUBSCRIPTION_PRICE_EUR'] = '19.99';
        $_SERVER['SUBSCRIPTION_COUPON_ID'] = $_ENV['SUBSCRIPTION_COUPON_ID'] = 'BLACKFRIDAY';
        $this->client->request('GET', '/');
        $this->assertSelectorTextContains('.home-hero__note', '€9.99 for the first month, then €19.99 a month');
        $this->assertSelectorTextContains('#pricing .home-pill', 'First month −50%');
        $this->assertSelectorTextContains('#pricing .home-price--plan', 'first month, then €19.99 a month');

        unset($_SERVER['SUBSCRIPTION_COUPON_ID'], $_ENV['SUBSCRIPTION_COUPON_ID']);
        $this->client->request('GET', '/?lang=lt');
        $this->assertSelectorTextContains('.home-hero__note', '30 d. nemokamai, vėliau 19,99 € per mėnesį');
    }

    /** Fresh from the quiz (no account yet): the full trial page for their dog, and Start goes to Stripe with the quiz token. */
    public function testAQuizResultOpensTheTrialPage(): void
    {
        $this->client->request('GET', '/quiz/');
        preg_match('/window\.ZQ_CONFIG = (\{.*?\});/s', $this->client->getResponse()->getContent(), $m);
        $cfg = json_decode($m[1], true);
        $this->assertSame('/trial/q/TOKEN', $cfg['trial']['page']);

        $this->client->request('POST', '/quiz/submit', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $cfg['accountToken']], json_encode([
            'email' => 'fresh.owner@example.com', 'first_name' => 'Ona', 'locale' => 'en', 'properties' => QuizAccountTest::result(), 'answers' => ['name' => 'Bella'],
        ]));
        $token = json_decode($this->client->getResponse()->getContent(), true)['trial'];

        $crawler = $this->client->request('GET', '/trial/q/' . $token);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.today-score__ring');
        $this->assertSelectorExists('.nowgoal');
        $this->assertSelectorExists('.trial-chart');
        $this->assertSelectorCount(2, 'form[action="/trial/start"] input[name="quiz"][value="' . $token . '"]');
        $this->assertSelectorNotExists('a[href="/logout"]');

        $this->client->submit($crawler->filter('.trial-head__cta')->form());
        $this->assertStringStartsWith('https://checkout.stripe.com/', (string) $this->client->getResponse()->headers->get('Location'));
        $p = FakeStripe::lastCheckoutParams();
        $this->assertSame('fresh.owner@example.com', $p['customer_email']);
        $this->assertSame($token, $p['metadata']['quiz']);
        $this->assertStringEndsWith('/trial/q/' . $token, $p['cancel_url']);

        // A made-up or expired token goes back to the quiz.
        $this->client->request('GET', '/trial/q/' . str_repeat('b', 64));
        $this->assertResponseRedirects('/quiz/');
    }

    public function testAQuizResultGoesStraightToTheTrialAndBecomesAnAccount(): void
    {
        $this->client->request('GET', '/quiz/');
        preg_match('/window\.ZQ_CONFIG = (\{.*?\});/s', $this->client->getResponse()->getContent(), $m);
        $cfg = json_decode($m[1], true);
        $this->assertSame('Start free trial', $cfg['trial']['start']);

        $this->client->request('POST', '/quiz/submit', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $cfg['accountToken']], json_encode([
            'email' => 'new.owner@example.com', 'first_name' => 'Ona', 'locale' => 'en', 'properties' => QuizAccountTest::result(), 'answers' => ['name' => 'Bella'],
        ]));
        $res = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('sent', $res['status']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $res['trial']);

        $this->client->request('POST', '/trial/start', ['_token' => $cfg['trial']['csrf'], 'quiz' => $res['trial']]);
        $this->assertStringStartsWith('https://checkout.stripe.com/', (string) $this->client->getResponse()->headers->get('Location'));
        $p = FakeStripe::lastCheckoutParams();
        $this->assertSame('new.owner@example.com', $p['customer_email']);
        $this->assertSame($res['trial'], $p['metadata']['quiz']);

        FakeStripe::$sessions['cs_test_quiz'] = ['id' => 'cs_test_quiz', 'mode' => 'subscription', 'status' => 'complete', 'subscription' => 'sub_test_1', 'metadata' => ['quiz' => $res['trial']]];
        $this->subscription('trialing');
        $this->client->request('GET', '/trial/done?session_id=cs_test_quiz');
        $this->assertResponseRedirects('/dashboard');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'new.owner@example.com']);
        $this->assertSame('trialing', $user->getSubscriptionStatus());
        $this->assertSame('cus_test_1', $user->getStripeCustomerId());
    }

    public function testSomeoneElsesEmailCannotBeUsedToGetIntoTheirAccount(): void
    {
        $this->createUser('owner@example.com');
        $submission = new QuizSubmission('owner@example.com', 'X', 'en', QuizAccountTest::result(), str_repeat('a', 64), 'ip');
        $this->em->persist($submission);
        $this->em->flush();
        $this->client->request('GET', '/quiz/');
        preg_match('/window\.ZQ_CONFIG = (\{.*?\});/s', $this->client->getResponse()->getContent(), $m);
        $csrf = json_decode($m[1], true)['trial']['csrf'];

        $this->client->request('POST', '/trial/start', ['_token' => $csrf, 'quiz' => str_repeat('a', 64)]);
        $this->assertResponseRedirects('/login');
        $this->assertSame([], FakeStripe::$requests);

        // Even with a finished checkout for it, coming back never signs in to the existing account.
        FakeStripe::$sessions['cs_test_x'] = ['id' => 'cs_test_x', 'mode' => 'subscription', 'status' => 'complete', 'subscription' => 'sub_test_1', 'metadata' => ['quiz' => str_repeat('a', 64)]];
        $this->subscription('trialing');
        $this->client->request('GET', '/trial/done?session_id=cs_test_x');
        $this->assertResponseRedirects('/login');
    }

    public function testStripeKeepsTheAccountInStep(): void
    {
        $user = $this->member();
        $user->setSubscription('trialing', 'sub_test_1', 'cus_test_1', new \DateTimeImmutable('+20 days'));
        $this->em->flush();
        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();

        // Cancelled, and the period is over: back to the offer.
        $this->signedWebhook(['id' => 'evt_1', 'type' => 'customer.subscription.deleted', 'data' => ['object' => $this->subscription('canceled', '', time() - 60)]]);
        $this->assertResponseIsSuccessful();
        $this->client->request('GET', '/dashboard');
        $this->assertResponseRedirects('/trial');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('h1', 'Your free trial has ended');
    }

    public function testAdminsAndTheSwitchOff(): void
    {
        $admin = $this->createUser('boss@example.com', 'Password123', ['ROLE_ADMIN']);
        $this->createDog($admin);
        $this->em->flush();
        $this->client->loginUser($admin);
        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();

        $_SERVER['PAYWALL'] = $_ENV['PAYWALL'] = 'off';
        $this->member();
        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
    }

    /** The form body of the last Checkout session made, decoded. */
    private function lastCheckout(): array
    {
        $posts = array_values(array_filter(FakeStripe::$requests, fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/v1/checkout/sessions')));
        $this->assertNotEmpty($posts);
        parse_str((string) end($posts)['body'], $params);

        return $params;
    }

    public function testOnlyTheFirstPlanHasTheFreeMonth(): void
    {
        $user = $this->member();
        $crawler = $this->client->request('GET', '/trial');
        $this->client->submit($crawler->selectButton('Start free trial')->form());
        $this->assertSame('30', $this->lastCheckout()['subscription_data']['trial_period_days'] ?? null);

        // The plan ran out (cancelled after the free month): coming back costs €9.99 from today.
        $user = $this->em->getRepository(User::class)->find($user->getId());
        $user->setSubscription('canceled', 'sub_old', 'cus_test_1', new \DateTimeImmutable('-2 days'));
        $this->em->flush();
        $crawler = $this->client->request('GET', '/trial');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Your free trial has ended');
        $this->assertSelectorNotExists('.plan-opt__ribbon');
        $this->assertSelectorTextContains('.plan-note', 'You pay €9.99 today, then every month.');
        $this->assertSelectorTextNotContains('.trial', 'Free for');
        $this->client->submit($crawler->selectButton('Start my plan')->form());
        $this->assertStringStartsWith('https://checkout.stripe.com/', (string) $this->client->getResponse()->headers->get('Location'));
        $params = $this->lastCheckout();
        $this->assertArrayNotHasKey('trial_period_days', $params['subscription_data'] ?? []);
        $this->assertSame('cus_test_1', $params['customer'] ?? null, 'same Stripe customer, so Stripe sees the history too');

        $this->client->request('GET', '/account');
        $this->assertSelectorTextContains('#plan', 'Your plan has ended.');
        $this->assertSelectorExists('#plan a[href="/trial"]');
    }

    public function testThePriceIncludesVat(): void
    {
        $this->member();
        $start = function (): array {
            $crawler = $this->client->request('GET', '/trial');
            $this->client->submit($crawler->selectButton('Start free trial')->form());
            return $this->lastCheckout();
        };

        // €9.99 is the final price: Stripe never adds VAT on top.
        $params = $start();
        $this->assertSame('999', $params['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('inclusive', $params['line_items'][0]['price_data']['tax_behavior']);
        $this->assertArrayNotHasKey('automatic_tax', $params);
        $this->assertArrayNotHasKey('default_tax_rates', $params['subscription_data']);

        // A Stripe Tax Rate puts the VAT on the receipts.
        $_SERVER['SUBSCRIPTION_TAX_RATE_ID'] = $_ENV['SUBSCRIPTION_TAX_RATE_ID'] = 'txr_pvm21';
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->loginUser($this->em->getRepository(User::class)->findOneBy([]));
        $this->assertSame(['txr_pvm21'], $start()['subscription_data']['default_tax_rates']);

        // Or Stripe Tax, by the customer's country.
        unset($_SERVER['SUBSCRIPTION_TAX_RATE_ID'], $_ENV['SUBSCRIPTION_TAX_RATE_ID']);
        $_SERVER['STRIPE_AUTOMATIC_TAX'] = $_ENV['STRIPE_AUTOMATIC_TAX'] = '1';
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->loginUser($this->em->getRepository(User::class)->findOneBy([]));
        $this->assertSame('true', $start()['automatic_tax']['enabled'] ?? null);
    }

    /** Euros on both addresses; only a ?usd link switches to dollars. */
    public function testEurosByDefaultOnBothAddresses(): void
    {
        $_SERVER['APP_URL_EN'] = $_ENV['APP_URL_EN'] = 'https://app.myzenoo.com';
        try {
            $this->member();
            foreach (['app.myzenoo.com' => '€9.99', 'app.zenoo.lt' => '9,99 €'] as $host => $price) {
                $this->client->getCookieJar()->clear();
                $this->client->loginUser($this->em->getRepository(User::class)->findOneBy([]));
                $this->client->request('GET', "https://$host/trial", [], [], ['HTTPS' => 'on']);
                $this->assertSelectorTextContains('.trial', $price, $host);
                $this->client->submit($this->client->getCrawler()->selectButton($host === 'app.zenoo.lt' ? 'Pradėti nemokamą bandymą' : 'Start free trial')->form());
                $this->assertSame('eur', $this->lastCheckout()['metadata']['currency'], $host);
            }
            // The US outreach link.
            $this->client->request('GET', 'https://app.myzenoo.com/quiz/?usd', [], [], ['HTTPS' => 'on']);
            $this->client->request('GET', 'https://app.myzenoo.com/trial', [], [], ['HTTPS' => 'on']);
            $this->assertSelectorTextContains('.trial', '$9.99');
        } finally {
            unset($_SERVER['APP_URL_EN'], $_ENV['APP_URL_EN']);
        }
    }

    /** A ?currency=usd link (or ?usd) shows and charges dollars, and stays chosen. */
    public function testADollarLinkGivesADollarCheckout(): void
    {
        $this->member();
        $start = function (): array {
            $crawler = $this->client->request('GET', '/trial');
            $this->client->submit($crawler->selectButton('Start free trial')->form());
            return $this->lastCheckout();
        };

        // Euros by default.
        $this->client->request('GET', '/trial');
        $this->assertSelectorTextContains('.trial', '€9.99');
        $this->assertSame('eur', $start()['line_items'][0]['price_data']['currency']);

        // The link: the quiz's trial card and the trial page say $9.99, and Checkout charges dollars.
        $this->client->request('GET', '/quiz/?currency=usd');
        $this->assertStringContainsString('then $9.99 a month', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/trial');
        $this->assertSelectorTextContains('.trial', '$9.99');
        $this->assertSelectorTextNotContains('.trial', '€');
        $p = $start();
        $this->assertSame('usd', $p['line_items'][0]['price_data']['currency']);
        $this->assertSame('999', $p['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('inclusive', $p['line_items'][0]['price_data']['tax_behavior'], '$9.99 is the final price');
        $this->assertSame('usd', $p['metadata']['currency']);
        $this->assertSame('usd', $p['subscription_data']['metadata']['currency']);

        // Lithuanian wording puts the sign after the number.
        $this->client->request('GET', '/trial?lang=lt');
        $this->assertSelectorTextContains('.trial', '9,99 $');
        $this->client->request('GET', '/trial?lang=en');

        // With the euro price in Stripe, the dollar price goes on the same product...
        $_SERVER['SUBSCRIPTION_PRICE_ID'] = $_ENV['SUBSCRIPTION_PRICE_ID'] = 'price_eur_coach';
        $p = $start();
        $this->assertSame('prod_test_coach', $p['line_items'][0]['price_data']['product']);
        // ...and a USD Price set in Coolify is used as it is.
        $_SERVER['SUBSCRIPTION_PRICE_ID_USD'] = $_ENV['SUBSCRIPTION_PRICE_ID_USD'] = 'price_usd_coach';
        $this->assertSame(['price' => 'price_usd_coach', 'quantity' => '1'], $start()['line_items'][0]);

        // ?currency=eur switches back; ?usd alone works too.
        $this->client->request('GET', '/?currency=eur');
        $this->assertSame(['price' => 'price_eur_coach', 'quantity' => '1'], $start()['line_items'][0]);
        $this->client->request('GET', '/quiz/?usd');
        $this->assertSame('price_usd_coach', $start()['line_items'][0]['price']);
    }

    /** Admins see the sample reviews (config/trial_reviews.yaml, public: false) to check the layout. */
    public function testSampleReviewsAreAdminOnly(): void
    {
        $admin = $this->createUser('boss@example.com', 'Password123', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);
        $this->client->request('GET', '/trial');
        $this->assertResponseRedirects('/dashboard', null, 'admins have access');
        $this->client->request('GET', '/trial?preview');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.trial-reviews__admin');
        $this->assertSelectorCount(3, '.review');
        $this->assertSelectorCount(2, '.plan-card');
        // ...and exactly as a customer sees it.
        $this->client->request('GET', '/trial?preview=customer');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('.trial-reviews');
        $this->assertSelectorCount(1, '.plan-card');
    }

    /**
     * The intro deal (SUBSCRIPTION_COUPON_ID, here €10 off once): €19.99 a month, the first month
     * €9.99, no free month. Anyone who had a plan before pays the full price.
     */
    public function testTheIntroDealReplacesTheFreeMonth(): void
    {
        $_SERVER['SUBSCRIPTION_PRICE_EUR'] = $_ENV['SUBSCRIPTION_PRICE_EUR'] = '19.99';
        $_SERVER['SUBSCRIPTION_COUPON_ID'] = $_ENV['SUBSCRIPTION_COUPON_ID'] = 'BLACKFRIDAY';
        $this->member();

        $crawler = $this->client->request('GET', '/trial');
        $this->assertSelectorTextContains('.trial-head__cta', 'Start for €9.99');
        $this->assertSelectorTextContains('.trial-head__terms', '€9.99 for the first month, then €19.99 a month');
        $this->assertSelectorTextContains('.plan-opt__ribbon', 'Black Friday: −50% first month');
        $this->assertSelectorTextContains('.plan-opt__deal', 'First month €9.99');
        $this->assertSelectorTextContains('.plan-opt', 'Then €19.99 a month');
        $this->assertSelectorTextContains('.plan-opt__price', '€0.33');
        $this->assertSelectorTextContains('.plan-note', 'You pay €9.99 today for the first month. From '
            . (new \IntlDateFormatter('en', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE))->format(new \DateTimeImmutable('+1 month')) . ', €19.99 a month.');
        $this->assertSelectorTextNotContains('.trial', 'free trial');
        $this->assertSelectorTextNotContains('.trial', 'Free for');

        $this->client->submit($crawler->filter('form[action="/trial/start"]')->form());
        $p = $this->lastCheckout();
        $this->assertArrayNotHasKey('trial_period_days', $p['subscription_data'], 'no free month');
        $this->assertSame([['coupon' => 'BLACKFRIDAY']], $p['discounts']);
        $this->assertArrayNotHasKey('allow_promotion_codes', $p, 'Stripe takes a discount or promotion codes, not both');
        $this->assertSame('1999', $p['line_items'][0]['price_data']['unit_amount']);

        // The quiz result's card says the same.
        $this->client->request('GET', '/quiz/');
        preg_match('/window\.ZQ_CONFIG = (\{.*?\});/s', $this->client->getResponse()->getContent(), $m);
        $trial = json_decode($m[1], true)['trial'];
        $this->assertSame('Start for €9.99', $trial['start']);
        $this->assertSame('Black Friday: −50% first month', $trial['badge']);
        $this->assertStringContainsString('€9.99 for the first month (−50%), then €19.99 a month.', $trial['terms']);

        // Someone who had a plan before: full price, no coupon.
        $user = $this->em->getRepository(User::class)->findOneBy([]);
        $user->setSubscription('canceled', 'sub_old', 'cus_old', new \DateTimeImmutable('-1 day'));
        $this->em->flush();
        $crawler = $this->client->request('GET', '/trial');
        $this->assertSelectorTextContains('.trial-head__cta', 'Start my plan');
        $this->assertSelectorTextContains('.plan-note', 'You pay €19.99 today, then every month.');
        $this->client->submit($crawler->filter('form[action="/trial/start"]')->form());
        $p = $this->lastCheckout();
        $this->assertArrayNotHasKey('discounts', $p);
        $this->assertArrayNotHasKey('trial_period_days', $p['subscription_data']);
    }

    /** A dollar coupon (SUBSCRIPTION_COUPON_ID_USD) gives the dollar deal (a ?usd link), and the dollar checkout uses it. */
    public function testTheIntroDealInDollars(): void
    {
        $_SERVER['SUBSCRIPTION_PRICE_USD'] = $_ENV['SUBSCRIPTION_PRICE_USD'] = '19.99';
        $_SERVER['SUBSCRIPTION_PRICE_EUR'] = $_ENV['SUBSCRIPTION_PRICE_EUR'] = '19.99';
        $_SERVER['SUBSCRIPTION_COUPON_ID'] = $_ENV['SUBSCRIPTION_COUPON_ID'] = 'BLACKFRIDAY';
        $_SERVER['SUBSCRIPTION_COUPON_ID_USD'] = $_ENV['SUBSCRIPTION_COUPON_ID_USD'] = 'BLACKFRIDAYUSD';
        $this->member();
        $crawler = $this->client->request('GET', '/trial?usd');
        $this->assertSelectorTextContains('.trial-head__cta', 'Start for $9.99');
        $this->assertSelectorTextContains('.plan-opt', 'Then $19.99 a month');
        $this->client->submit($crawler->filter('.trial-head__cta')->form());
        $p = $this->lastCheckout();
        $this->assertSame([['coupon' => 'BLACKFRIDAYUSD']], $p['discounts']);
        $this->assertSame('usd', $p['line_items'][0]['price_data']['currency']);
    }

    /** Without a dollar coupon a ?usd visitor isn't offered the deal: Stripe won't put a euro coupon on a dollar checkout. */
    public function testWithoutADollarCouponDollarsPayTheFullPrice(): void
    {
        $_SERVER['SUBSCRIPTION_PRICE_USD'] = $_ENV['SUBSCRIPTION_PRICE_USD'] = '19.99';
        $_SERVER['SUBSCRIPTION_PRICE_EUR'] = $_ENV['SUBSCRIPTION_PRICE_EUR'] = '19.99';
        $_SERVER['SUBSCRIPTION_COUPON_ID'] = $_ENV['SUBSCRIPTION_COUPON_ID'] = 'BLACKFRIDAY';
        $this->member();
        $crawler = $this->client->request('GET', '/trial?usd');
        $this->assertSelectorTextContains('.trial-head__cta', 'Start my plan');
        $this->client->submit($crawler->filter('.trial-head__cta')->form());
        $this->assertArrayNotHasKey('discounts', $this->lastCheckout());
    }

    /** A link picks the offer (?offer=trial, ?offer=deal), and it stays for the visit after: no redeploy to switch a campaign. */
    public function testALinkPicksTheOffer(): void
    {
        $_SERVER['SUBSCRIPTION_PRICE_EUR'] = $_ENV['SUBSCRIPTION_PRICE_EUR'] = '19.99';
        $_SERVER['SUBSCRIPTION_COUPON_ID'] = $_ENV['SUBSCRIPTION_COUPON_ID'] = 'BLACKFRIDAY';
        $this->member();

        // The 7-day free trial, then the full price.
        $crawler = $this->client->request('GET', '/trial?offer=trial');
        $this->assertSelectorTextContains('.trial-head__cta', 'Start free trial');
        $this->assertSelectorTextContains('.plan-opt__ribbon', '7 days free');
        $this->assertSelectorTextContains('.trial-head__terms', '7 days free');
        $this->assertSelectorTextContains('.plan-note', (new \IntlDateFormatter('en', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE))->format(new \DateTimeImmutable('+7 days')));
        $this->assertSelectorTextNotContains('.trial', '€9.99');
        $this->assertSelectorTextNotContains('.trial', 'free month');
        $this->client->submit($crawler->filter('form[action="/trial/start"]')->form());
        $p = $this->lastCheckout();
        $this->assertSame('7', $p['subscription_data']['trial_period_days']);
        $this->assertArrayNotHasKey('discounts', $p);
        $this->assertSame('1999', $p['line_items'][0]['price_data']['unit_amount']);

        // Kept for the rest of the visit: the quiz card and the front page say the same.
        $this->client->request('GET', '/quiz/');
        preg_match('/window\.ZQ_CONFIG = (\{.*?\});/s', $this->client->getResponse()->getContent(), $m);
        $trial = json_decode($m[1], true)['trial'];
        $this->assertSame('Start free trial', $trial['start']);
        $this->assertSame('7 days free', $trial['badge']);
        $this->assertStringContainsString('Free for 7 days, then €19.99 a month.', $trial['terms']);

        // ?offer=deal: the first month at the coupon price.
        $this->client->request('GET', '/trial?offer=deal');
        $this->assertSelectorTextContains('.trial-head__cta', 'Start for €9.99');
        $this->client->request('GET', '/trial?offer=trial');
        $this->assertSelectorTextContains('.trial-head__cta', 'Start free trial');
        // ?offer=default: back to the address's own offer (here the deal).
        $this->client->request('GET', '/trial?offer=default');
        $this->assertSelectorTextContains('.trial-head__cta', 'Start for €9.99');
        $this->client->request('GET', '/trial');
        $this->assertSelectorTextContains('.trial-head__cta', 'Start for €9.99');
    }

    /** FREE_TRIAL_HOSTS: app.myzenoo.com has the 7-day trial by default, the other addresses the deal; a link still switches. */
    public function testAnAddressCanHaveTheFreeTrialByDefault(): void
    {
        $_SERVER['SUBSCRIPTION_PRICE_EUR'] = $_ENV['SUBSCRIPTION_PRICE_EUR'] = '19.99';
        $_SERVER['SUBSCRIPTION_PRICE_USD'] = $_ENV['SUBSCRIPTION_PRICE_USD'] = '19.99';
        $_SERVER['SUBSCRIPTION_COUPON_ID'] = $_ENV['SUBSCRIPTION_COUPON_ID'] = 'BLACKFRIDAY';
        $_SERVER['SUBSCRIPTION_COUPON_ID_USD'] = $_ENV['SUBSCRIPTION_COUPON_ID_USD'] = 'BLACKFRIDAYUSD';
        $_SERVER['FREE_TRIAL_HOSTS'] = $_ENV['FREE_TRIAL_HOSTS'] = 'app.myzenoo.com';
        $this->client->setServerParameter('HTTP_HOST', 'app.myzenoo.com');
        $user = $this->member();

        $crawler = $this->client->request('GET', '/trial?usd');
        $this->assertSelectorTextContains('.trial-head__cta', 'Start free trial');
        $this->assertSelectorTextContains('.plan-opt__ribbon', '7 days free');
        $this->assertSelectorTextContains('.plan-opt', '$19.99');
        $this->client->submit($crawler->filter('form[action="/trial/start"]')->form());
        $p = $this->lastCheckout();
        $this->assertSame('7', $p['subscription_data']['trial_period_days']);
        $this->assertArrayNotHasKey('discounts', $p);
        $this->assertSame('usd', $p['line_items'][0]['price_data']['currency']);

        $this->client->request('GET', '/trial?offer=deal');
        $this->assertSelectorTextContains('.trial-head__cta', 'Start for $9.99');

        // Another address keeps the deal.
        $this->client->setServerParameter('HTTP_HOST', 'app.zenoo.lt');
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($user);
        $this->client->request('GET', '/trial');
        $this->assertSelectorTextContains('.trial-head__cta', '9,99');
    }

    /** The influencer link (?offer=30d): 30 free days, then 9.99 every month, on a first plan only. */
    public function testTheInfluencerLink(): void
    {
        $_SERVER['SUBSCRIPTION_PRICE_EUR'] = $_ENV['SUBSCRIPTION_PRICE_EUR'] = '19.99';
        $_SERVER['SUBSCRIPTION_COUPON_ID'] = $_ENV['SUBSCRIPTION_COUPON_ID'] = 'BLACKFRIDAY';
        $user = $this->member();

        $crawler = $this->client->request('GET', '/trial?lang=lt&offer=30d');
        $this->assertSelectorTextContains('.plan-opt__ribbon', '30 d. nemokamai');
        $this->assertSelectorTextContains('.plan-opt__deal s', '19,99');
        $this->assertSelectorTextContains('.plan-opt__deal b', '9,99');
        $this->assertSelectorTextContains('.plan-note', '9,99');
        $this->assertSelectorTextNotContains('.plan-note', '19,99');
        $this->client->submit($crawler->filter('form[action="/trial/start"]')->form());
        $p = $this->lastCheckout();
        $this->assertSame('30', $p['subscription_data']['trial_period_days']);
        $this->assertSame('999', $p['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('eur', $p['line_items'][0]['price_data']['currency']);
        $this->assertSame('month', $p['line_items'][0]['price_data']['recurring']['interval']);
        $this->assertSame('30d', $p['metadata']['offer']);
        $this->assertArrayNotHasKey('discounts', $p);
        $this->assertArrayNotHasKey('allow_promotion_codes', $p);

        // Someone who had a plan before pays the full price, with no free days.
        $user = $this->em->getRepository(\App\Entity\User::class)->find($user->getId());
        $user->setSubscription('canceled', 'sub_old', 'cus_old', new \DateTimeImmutable('-1 day'));
        $this->em->flush();
        $crawler = $this->client->request('GET', '/trial?lang=lt&offer=30d');
        $this->client->submit($crawler->filter('form[action="/trial/start"]')->form());
        $p = $this->lastCheckout();
        $this->assertArrayNotHasKey('trial_period_days', $p['subscription_data']);
        $this->assertSame('1999', $p['line_items'][0]['price_data']['unit_amount']);
    }
}

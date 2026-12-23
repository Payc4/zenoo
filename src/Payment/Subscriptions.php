<?php

namespace App\Payment;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The ZENOO app subscription: the quiz and the Bowl Score are free; recommendations, the plan, the
 * coach and the lessons open with a month's free trial (card taken at Stripe Checkout), then a
 * monthly price.
 *
 * The paywall is on only when Stripe is ready (key and webhook secret) and a price is set
 * (SUBSCRIPTION_PRICE_ID, a Stripe Price, or SUBSCRIPTION_PRICE_EUR for an inline monthly price),
 * so a half-configured site never locks people out with no way to pay. PAYWALL=off switches it off.
 *
 * VAT: SUBSCRIPTION_PRICE_EUR is what the customer pays, VAT included (tax_behavior "inclusive"):
 * Stripe never adds tax on top. To show the VAT on Stripe's receipts and invoices, either
 * - SUBSCRIPTION_TAX_RATE_ID: a Stripe Tax Rate (e.g. "PVM 21 %", inclusive), or
 * - STRIPE_AUTOMATIC_TAX=1: Stripe Tax works out the VAT by the customer's country (Stripe Tax must
 *   be set up in the Stripe account first).
 * With SUBSCRIPTION_PRICE_ID, the Stripe Price itself must be set to "inclusive".
 *
 * Intro deal instead of the free month: SUBSCRIPTION_COUPON_ID, a Stripe coupon ("once", e.g. €10 off
 * €19.99 → €9.99 for the first month). While it's set, a first plan starts at once with the coupon
 * applied and no free month; anyone who had a plan before pays the full price. The intro price shown
 * is worked out from the coupon itself (read from Stripe, cached for an hour), so it always matches
 * what Stripe charges. A coupon with a fixed amount needs that amount in each currency it's used in
 * (Stripe: "Add currency"); without one, that currency simply pays the full price.
 *
 * The free trial instead of the deal: a first plan starts with FREE_TRIAL_DAYS free days (default 7),
 * then the full price. A link chooses it (?offer=trial, App\Payment\Offer), or the deal (?offer=deal),
 * so a campaign can switch without a redeploy. Without a choice, the addresses in FREE_TRIAL_HOSTS
 * (comma-separated, e.g. "app.myzenoo.com") have the free trial and the others the deal; with no
 * coupon set at all, the free month (TRIAL_DAYS).
 *
 * The influencer link (?offer=30d): a first plan starts with PARTNER_DAYS free days, then costs
 * PARTNER_PRICE every month for as long as it runs. It is a price of its own on the same Stripe
 * product, not a coupon, so nothing needs setting up in Stripe and it can't run out after one month.
 *
 * US dollars (a ?usd link, App\Payment\Currency): SUBSCRIPTION_PRICE_ID_USD, a USD Stripe Price, if
 * set; otherwise an inline monthly price of SUBSCRIPTION_PRICE_USD (default 9.99) on the same Stripe
 * product as the euro price. Like the euro price it is the final price, any tax included. A USD
 * Price in Stripe should be set to "inclusive" as well.
 */
final class Subscriptions
{
    public const TRIAL_DAYS = 30;
    /** The influencer link (?offer=30d): free days, then this much a month (euros or dollars). */
    public const PARTNER_DAYS = 30;
    public const PARTNER_PRICE = 9.99;

    public function __construct(
        private readonly StripeClient $stripe,
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%env(default::SUBSCRIPTION_PRICE_ID)%')] private readonly ?string $priceId,
        #[Autowire('%env(default::SUBSCRIPTION_PRICE_EUR)%')] private readonly ?string $priceEur,
        #[Autowire('%env(default::PAYWALL)%')] private readonly ?string $paywall,
        #[Autowire('%env(default::TRIAL_BADGE_UNTIL)%')] private readonly ?string $badgeUntil,
        #[Autowire('%env(default::SUBSCRIPTION_TAX_RATE_ID)%')] private readonly ?string $taxRateId = null,
        #[Autowire('%env(default::STRIPE_AUTOMATIC_TAX)%')] private readonly ?string $automaticTax = null,
        #[Autowire('%env(default::SUBSCRIPTION_PRICE_ID_USD)%')] private readonly ?string $priceIdUsd = null,
        #[Autowire('%env(default:app.subscription.price_usd_default:SUBSCRIPTION_PRICE_USD)%')] private readonly ?string $priceUsd = null,
        #[Autowire('%env(default::SUBSCRIPTION_COUPON_ID)%')] private readonly ?string $couponId = null,
        // Stripe Checkout only takes a fixed-amount coupon in its own (default) currency, so dollar
        // checkouts need a coupon made in dollars.
        #[Autowire('%env(default::SUBSCRIPTION_COUPON_ID_USD)%')] private readonly ?string $couponIdUsd = null,
        private readonly ?\Symfony\Contracts\Cache\CacheInterface $cache = null,
        #[Autowire('%env(default::FREE_TRIAL_HOSTS)%')] private readonly ?string $freeTrialHosts = null,
        #[Autowire('%env(default::FREE_TRIAL_DAYS)%')] private readonly ?string $freeTrialDays = null,
        private readonly ?\Symfony\Component\HttpFoundation\RequestStack $requests = null,
    ) {
    }

    public function isEnabled(): bool
    {
        return strtolower(trim((string) $this->paywall)) !== 'off'
            && $this->stripe->isReady()
            && ($this->priceId !== null && trim($this->priceId) !== '' || $this->monthlyPrice() !== null);
    }

    /** Monthly price for the page ("then €9.99 a month"), when set as a number. */
    public function monthlyPrice(string $currency = Currency::EUR): ?float
    {
        $v = str_replace(',', '.', trim((string) ($currency === Currency::USD ? $this->priceUsd : $this->priceEur)));
        return is_numeric($v) && (float) $v > 0 ? round((float) $v, 2) : null;
    }

    /** The monthly price as shown ("€9.99", "9,99 €", "$9.99"), or null when it isn't set as a number. */
    public function priceLabel(string $currency, string $locale): ?string
    {
        $price = $this->monthlyPrice($currency);

        return $price === null ? null : Currency::format($price, $currency, $locale);
    }

    /** Whether the intro deal is on for this visit: a coupon is set and the visit doesn't have the free trial (the deal replaces it). */
    public function hasIntroCoupon(): bool
    {
        return trim((string) $this->couponId) !== '' && !$this->isFreeTrial();
    }

    /** How many free days a first plan starts with: FREE_TRIAL_DAYS with the free trial, otherwise the free month. */
    public function trialDays(): int
    {
        if ($this->isPartner()) {
            return self::PARTNER_DAYS;
        }
        if (!$this->isFreeTrial()) {
            return self::TRIAL_DAYS;
        }
        $days = (int) trim((string) $this->freeTrialDays);

        return $days > 0 && $days <= 90 ? $days : 7;
    }

    /** Whether this visit came from an influencer's link (?offer=30d). */
    private function isPartner(): bool
    {
        return Offer::of($this->requests?->getMainRequest()) === Offer::PARTNER;
    }

    /** Whether this visit has a free trial: its link chose one (?offer=trial, ?offer=30d), or it chose nothing and the address is one of FREE_TRIAL_HOSTS. */
    private function isFreeTrial(): bool
    {
        $request = $this->requests?->getMainRequest();
        $chosen = Offer::of($request);
        if ($chosen !== null) {
            return $chosen !== Offer::DEAL;
        }
        $host = strtolower((string) $request?->getHost());
        if ($host === '') {
            return false;
        }
        $hosts = array_filter(array_map(fn ($h) => strtolower(trim($h)), explode(',', (string) $this->freeTrialHosts)));

        return \in_array($host, $hosts, true);
    }

    /** The first month's price with the coupon, in this currency; null when there's no deal in it. */
    public function introPrice(string $currency = Currency::EUR): ?float
    {
        $price = $this->monthlyPrice($currency);
        $coupon = $this->hasIntroCoupon() ? $this->coupon($this->couponIdFor($currency)) : null;
        if ($price === null || $coupon === null || empty($coupon['valid'] ?? true)) {
            return null;
        }
        if (!empty($coupon['percent_off'])) {
            return round($price * (1 - (float) $coupon['percent_off'] / 100), 2);
        }
        // A fixed amount works only in the coupon's own currency: Stripe refuses a euro coupon on a
        // dollar checkout ("The coupon default currency (eur) does not match the line item currency (usd)"),
        // even when the coupon has a dollar amount added.
        $off = strtolower((string) ($coupon['currency'] ?? '')) === $currency ? ($coupon['amount_off'] ?? null) : null;

        return $off === null ? null : max(0.0, round($price - $off / 100, 2));
    }

    /** Whether this person's checkout gets the intro deal: the coupon is set, works in their currency, and it's their first plan. */
    public function introDeal(?User $user, string $currency = Currency::EUR): bool
    {
        return $this->hasIntroCoupon() && !$this->trialUsed($user) && $this->introPrice($currency) !== null;
    }

    /**
     * Everything the pages say about the offer for this person:
     * mode "intro" (first month at the coupon price), "trial" (free days: trialDays()) or "paid" (full price now).
     *
     * @return array{mode: string, price: ?string, perDay: ?string, intro: ?string, introPerDay: ?string, days: int, next: \DateTimeImmutable, badge: bool, fullPrice: ?string}
     */
    public function offer(?User $user, string $currency, string $locale): array
    {
        $mode = $this->introDeal($user, $currency) ? 'intro' : (!$this->hasIntroCoupon() && !$this->trialUsed($user) ? 'trial' : 'paid');
        $intro = $mode === 'intro' ? $this->introPrice($currency) : null;
        $now = new \DateTimeImmutable();
        $full = $this->priceLabel($currency, $locale);
        // The influencer link's lower monthly price, on a first plan only.
        $partner = $mode === 'trial' && $this->isPartner();

        return [
            'mode' => $mode,
            'price' => $partner ? Currency::format(self::PARTNER_PRICE, $currency, $locale) : $full,
            'perDay' => $partner ? Currency::format(round(self::PARTNER_PRICE / 30, 2), $currency, $locale) : $this->perDayLabel($currency, $locale),
            // The usual price, crossed out next to a lower one; null when there's nothing to compare.
            'fullPrice' => $partner && ($this->monthlyPrice($currency) ?? 0) > self::PARTNER_PRICE ? $full : null,
            'intro' => $intro === null ? null : Currency::format($intro, $currency, $locale),
            'introPerDay' => $intro === null ? null : Currency::format(round($intro / 30, 2), $currency, $locale),
            'days' => $this->trialDays(),
            // When the full monthly price is first charged.
            'next' => match ($mode) { 'intro' => $now->modify('+1 month'), 'trial' => $now->modify('+' . $this->trialDays() . ' days'), default => $now },
            'badge' => $this->showBadge(),
        ];
    }

    /** The coupon for a checkout in this currency: the dollar one (if set) for dollars, otherwise the main one. */
    private function couponIdFor(string $currency): string
    {
        $usd = trim((string) $this->couponIdUsd);

        return $currency === Currency::USD && $usd !== '' ? $usd : trim((string) $this->couponId);
    }

    /** @return array<string, mixed>|null The coupon from Stripe (cached for an hour), or null. */
    private function coupon(string $id): ?array
    {
        if ($id === '') {
            return null;
        }
        $fetch = function () use ($id): ?array {
            try {
                return $this->stripe->retrieveCoupon($id);
            } catch (StripeException) {
                return null;
            }
        };
        if ($this->cache === null) {
            return $fetch();
        }

        return $this->cache->get('stripe_coupon_' . sha1($id), function (\Symfony\Contracts\Cache\ItemInterface $item) use ($fetch) {
            $coupon = $fetch();
            $item->expiresAfter($coupon === null ? 60 : 3600);

            return $coupon;
        });
    }

    /** Whether this person may use the app (admins, and everyone while the paywall is off). */
    public function hasAccess(?User $user, bool $isAdmin = false): bool
    {
        return $isAdmin || !$this->isEnabled() || ($user !== null && $user->hasActiveSubscription());
    }

    /** The monthly price per day ("€0.33", "0,33 €"), for the plan card; null when no price is set. */
    public function perDayLabel(string $currency, string $locale): ?string
    {
        $price = $this->monthlyPrice($currency);

        return $price === null ? null : Currency::format(round($price / 30, 2), $currency, $locale);
    }

    /** The "Special offer" badge on the trial, until the end of TRIAL_BADGE_UNTIL (default 7 Dec 2026). */
    public function showBadge(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
    {
        $until = \DateTimeImmutable::createFromFormat('!Y-m-d', trim((string) $this->badgeUntil) ?: '2026-12-07', new \DateTimeZone('Europe/Vilnius'));
        return $until !== false && $now < $until->modify('+1 day');
    }

    /** Only the first plan has the free month: anyone who had one before pays from day one. */
    public function trialUsed(?User $user): bool
    {
        return $user !== null && $user->getSubscriptionStatus() !== null;
    }

    /**
     * A Stripe Checkout page for the trial. For a signed-in member $user is set; for someone fresh
     * from the quiz, $submissionToken (their quiz result) and $email, and the account is made when
     * they come back (TrialController::done).
     */
    public function checkoutUrl(?User $user, ?string $submissionToken, ?string $email, string $locale, string $cancelUrl, string $currency = Currency::EUR): string
    {
        $item = $currency === Currency::USD ? $this->usdItem() : ($this->priceId !== null && trim($this->priceId) !== ''
            ? ['price' => trim($this->priceId), 'quantity' => 1]
            : ['quantity' => 1, 'price_data' => [
                'currency' => 'eur',
                'unit_amount' => (int) round(($this->monthlyPrice() ?? 0) * 100),
                'recurring' => ['interval' => 'month'],
                'product_data' => ['name' => 'ZENOO app'],
                'tax_behavior' => 'inclusive', // €9.99 is the final price, VAT included
            ]]);
        $partner = $this->isPartner() && !$this->trialUsed($user);
        if ($partner) {
            $item = $this->inlineItem($currency, self::PARTNER_PRICE);
        }
        $metadata = array_filter(['user_id' => $user?->getId(), 'quiz' => $submissionToken, 'locale' => $locale, 'currency' => $currency, 'offer' => $partner ? Offer::PARTNER : null], fn ($v) => $v !== null && $v !== '');
        $params = [
            'mode' => 'subscription',
            'line_items' => [$item],
            // The intro deal (coupon) replaces the free month; without a coupon, a first plan gets the free month.
            'subscription_data' => ($this->hasIntroCoupon() || $this->trialUsed($user) ? [] : ['trial_period_days' => $this->trialDays()]) + ['metadata' => $metadata],
            'payment_method_collection' => 'always',
            'metadata' => $metadata,
            'locale' => \in_array($locale, ['lt', 'pl', 'en'], true) ? $locale : 'auto',
            'allow_promotion_codes' => 'true',
            'success_url' => $this->urls->generate('app_trial_done', [], UrlGeneratorInterface::ABSOLUTE_URL) . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $cancelUrl,
        ];
        if ($this->introDeal($user, $currency)) {
            // Stripe takes either a discount or the promotion-code box, not both.
            $params['discounts'] = [['coupon' => $this->couponIdFor($currency)]];
            unset($params['allow_promotion_codes']);
        }
        if ($partner) {
            unset($params['allow_promotion_codes']); // already half price: no code on top
        }
        $taxRate = trim((string) $this->taxRateId);
        if ($taxRate !== '') {
            $params['subscription_data']['default_tax_rates'] = [$taxRate];
        } elseif (\in_array(strtolower(trim((string) $this->automaticTax)), ['1', 'true', 'on', 'yes'], true)) {
            $params['automatic_tax'] = ['enabled' => 'true'];
            if ($user?->getStripeCustomerId()) {
                $params['customer_update'] = ['address' => 'auto']; // Stripe Tax needs the address
            }
        }
        if ($user?->getStripeCustomerId()) {
            $params['customer'] = $user->getStripeCustomerId();
        } elseif ($user || $email) {
            $params['customer_email'] = $user ? $user->getEmail() : $email;
        }
        // The key covers everything sent: a double click reuses the session, but a changed request
        // (another currency, the deal switched on) is a new one instead of Stripe's "same key, other parameters" error.
        $session = $this->stripe->createCheckoutSession($params, 'trial-' . sha1(json_encode($params) . date('Y-m-d-H')));

        return (string) $session['url'];
    }

    /** The dollar line item: the USD Stripe Price, or $9.99 a month on the euro price's product. */
    private function usdItem(): array
    {
        if (($id = trim((string) $this->priceIdUsd)) !== '') {
            return ['price' => $id, 'quantity' => 1];
        }

        return $this->inlineItem(Currency::USD, $this->monthlyPrice(Currency::USD) ?? 9.99);
    }

    /** A monthly price of this amount on the euro price's Stripe product (final price, any tax included). */
    private function inlineItem(string $currency, float $amount): array
    {
        $product = null;
        if (($eurId = trim((string) $this->priceId)) !== '') {
            try {
                $product = $this->stripe->retrievePrice($eurId)['product'] ?? null;
                $product = \is_array($product) ? ($product['id'] ?? null) : $product;
            } catch (StripeException) {
                $product = null;
            }
        }

        return ['quantity' => 1, 'price_data' => [
            'currency' => $currency,
            'unit_amount' => (int) round($amount * 100),
            'recurring' => ['interval' => 'month'],
            'tax_behavior' => 'inclusive', // $9.99 is the final price, as €9.99 is
        ] + (\is_string($product) && $product !== '' ? ['product' => $product] : ['product_data' => ['name' => 'ZENOO app']])];
    }

    /** Copies a Stripe subscription (from Checkout, a webhook or a fetch) onto its account. */
    public function apply(array $subscription, ?User $user = null): ?User
    {
        $user ??= $this->users->findOneBy(['subscriptionId' => $subscription['id'] ?? ''])
            ?? (($c = $subscription['customer'] ?? null) && \is_string($c) ? $this->users->findOneBy(['stripeCustomerId' => $c]) : null)
            ?? (($id = $subscription['metadata']['user_id'] ?? null) ? $this->users->find((int) $id) : null);
        if (!$user) {
            return null;
        }
        $end = $subscription['trial_end'] ?? null;
        $periodEnd = $subscription['current_period_end'] ?? $subscription['items']['data'][0]['current_period_end'] ?? null;
        $until = max((int) $end, (int) $periodEnd);
        $user->setSubscription(
            (string) ($subscription['status'] ?? 'incomplete'),
            (string) ($subscription['id'] ?? '') ?: null,
            \is_string($subscription['customer'] ?? null) ? $subscription['customer'] : ($subscription['customer']['id'] ?? null),
            $until > 0 ? (new \DateTimeImmutable())->setTimestamp($until) : null,
        );
        $this->em->flush();

        return $user;
    }

    /** A Stripe customer portal page (change card, cancel). */
    public function portalUrl(User $user, string $returnUrl): ?string
    {
        if (!$user->getStripeCustomerId()) {
            return null;
        }
        return (string) ($this->stripe->createPortalSession($user->getStripeCustomerId(), $returnUrl)['url'] ?? '') ?: null;
    }

    public function stripe(): StripeClient
    {
        return $this->stripe;
    }
}

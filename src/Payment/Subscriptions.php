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
 * US dollars (a ?usd link, App\Payment\Currency): SUBSCRIPTION_PRICE_ID_USD, a USD Stripe Price, if
 * set; otherwise an inline monthly price of SUBSCRIPTION_PRICE_USD (default 9.99) on the same Stripe
 * product as the euro price. Like the euro price it is the final price, any tax included. A USD
 * Price in Stripe should be set to "inclusive" as well.
 */
final class Subscriptions
{
    public const TRIAL_DAYS = 30;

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
        $metadata = array_filter(['user_id' => $user?->getId(), 'quiz' => $submissionToken, 'locale' => $locale, 'currency' => $currency], fn ($v) => $v !== null && $v !== '');
        $params = [
            'mode' => 'subscription',
            'line_items' => [$item],
            'subscription_data' => ($this->trialUsed($user) ? [] : ['trial_period_days' => self::TRIAL_DAYS]) + ['metadata' => $metadata],
            'payment_method_collection' => 'always',
            'metadata' => $metadata,
            'locale' => \in_array($locale, ['lt', 'pl', 'en'], true) ? $locale : 'auto',
            'allow_promotion_codes' => 'true',
            'success_url' => $this->urls->generate('app_trial_done', [], UrlGeneratorInterface::ABSOLUTE_URL) . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $cancelUrl,
        ];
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
        $session = $this->stripe->createCheckoutSession($params, 'trial-' . sha1(json_encode($metadata) . date('Y-m-d-H')));

        return (string) $session['url'];
    }

    /** The dollar line item: the USD Stripe Price, or $9.99 a month on the euro price's product. */
    private function usdItem(): array
    {
        if (($id = trim((string) $this->priceIdUsd)) !== '') {
            return ['price' => $id, 'quantity' => 1];
        }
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
            'currency' => 'usd',
            'unit_amount' => (int) round(($this->monthlyPrice(Currency::USD) ?? 9.99) * 100),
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

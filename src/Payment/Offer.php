<?php

namespace App\Payment;

use Symfony\Component\HttpFoundation\Request;

/**
 * Which first-plan offer a visitor gets, chosen by the link they came from, so the offer can be
 * switched for a campaign without touching the server:
 *
 *   ?offer=deal     the intro deal: first month at the coupon price (SUBSCRIPTION_COUPON_ID), then full price
 *   ?offer=trial    a free trial: FREE_TRIAL_DAYS free days (default 7), then full price
 *   ?offer=30d      the influencer link: 30 free days, then half price (€9.99) every month
 *   ?offer=default  back to the address's own offer
 *
 * The choice is kept in the zn_offer cookie for 90 days (OfferSubscriber), like ?usd for the currency,
 * and both go together: app.myzenoo.com/quiz/?usd&offer=trial. Without a choice, each address has
 * its own default (Subscriptions: FREE_TRIAL_HOSTS get the free trial, the others the deal).
 */
final class Offer
{
    public const COOKIE = 'zn_offer';
    public const DEAL = 'deal';
    public const TRIAL = 'trial';
    /** For influencers' followers. The name is neutral because followers see it in the link. */
    public const PARTNER = '30d';
    public const ALL = [self::DEAL, self::TRIAL, self::PARTNER];
    /** Clears the choice. */
    public const DEFAULT = 'default';

    /** The offer a link asks for: one of ALL, DEFAULT, or null when the link says nothing. */
    public static function fromQuery(Request $request): ?string
    {
        $asked = strtolower(trim((string) $request->query->get('offer', '')));

        return \in_array($asked, [...self::ALL, self::DEFAULT], true) ? $asked : null;
    }

    /** This visit's chosen offer, or null for the address's default. */
    public static function of(?Request $request): ?string
    {
        if ($request === null) {
            return null;
        }
        $o = $request->attributes->has('_offer') ? $request->attributes->get('_offer') : $request->cookies->get(self::COOKIE);

        return \in_array($o, self::ALL, true) ? $o : null;
    }
}

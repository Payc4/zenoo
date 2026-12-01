<?php

namespace App\Payment;

use Symfony\Component\HttpFoundation\Request;

/**
 * The plan's currency for this visitor: euros by default, US dollars for the US outreach. A link
 * with ?currency=usd (or just ?usd) switches to dollars and ?currency=eur back; the choice is kept
 * in the zn_currency cookie (CurrencySubscriber), so it lasts through the quiz, the account and
 * Stripe Checkout.
 */
final class Currency
{
    public const COOKIE = 'zn_currency';
    public const EUR = 'eur';
    public const USD = 'usd';
    public const ALL = [self::EUR, self::USD];

    /** The currency a link asks for, if any. */
    public static function fromQuery(Request $request): ?string
    {
        $asked = strtolower(trim((string) $request->query->get('currency', '')));
        if (\in_array($asked, self::ALL, true)) {
            return $asked;
        }
        foreach (self::ALL as $c) {
            if ($request->query->has($c)) {
                return $c;
            }
        }

        return null;
    }

    public static function of(Request $request): string
    {
        $c = $request->attributes->get('_currency') ?? $request->cookies->get(self::COOKIE);

        return \in_array($c, self::ALL, true) ? $c : self::EUR;
    }

    /** "€9.99" / "$9.99" in English, "9,99 €" / "9,99 $" in the other languages. */
    public static function format(float $amount, string $currency, string $locale): string
    {
        $symbol = $currency === self::USD ? '$' : '€';
        $number = number_format($amount, 2, \App\Locale::decimalSeparator($locale), ' ');

        return $locale === 'en' ? $symbol . $number : $number . ' ' . $symbol;
    }
}

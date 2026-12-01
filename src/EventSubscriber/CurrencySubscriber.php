<?php

namespace App\EventSubscriber;

use App\Payment\Currency;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The plan's currency for each visit: euros, unless a link asked for dollars (?usd or ?currency=usd,
 * e.g. app.myzenoo.com/quiz/?usd for the US outreach). That choice is kept for 90 days;
 * ?currency=eur (or ?eur) switches back. See App\Payment\Currency.
 */
final class CurrencySubscriber implements EventSubscriberInterface
{
    private ?string $chosen = null;


    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => [['onRequest', 20]], KernelEvents::RESPONSE => [['onResponse', 0]]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $asked = $event->isMainRequest() ? Currency::fromQuery($request) : null;
        if ($asked !== null) {
            $this->chosen = $asked;
            $request->attributes->set('_currency', $asked);
            return;
        }
        $kept = $request->cookies->get(Currency::COOKIE);
        if (\in_array($kept, Currency::ALL, true)) {
            $request->attributes->set('_currency', $kept);
            return;
        }
        $request->attributes->set('_currency', Currency::EUR);
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($this->chosen !== null && $event->isMainRequest()) {
            $event->getResponse()->headers->setCookie(Cookie::create(Currency::COOKIE, $this->chosen, new \DateTimeImmutable('+90 days'), '/', null, null, false, Cookie::SAMESITE_LAX));
            $this->chosen = null;
        }
    }
}

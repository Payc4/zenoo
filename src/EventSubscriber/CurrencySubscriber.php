<?php

namespace App\EventSubscriber;

use App\Payment\Currency;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The plan's currency for each visit: the English address (APP_URL_EN, app.myzenoo.com) is in US
 * dollars, every other address (app.zenoo.lt) in euros. A ?currency=eur / ?currency=usd link
 * overrides that for 90 days (see App\Payment\Currency), e.g. to try the other checkout.
 */
final class CurrencySubscriber implements EventSubscriberInterface
{
    private ?string $chosen = null;

    public function __construct(#[Autowire('%env(default::APP_URL_EN)%')] private readonly ?string $englishUrl = null)
    {
    }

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
        $english = strtolower((string) parse_url(trim((string) $this->englishUrl), PHP_URL_HOST));
        $request->attributes->set('_currency', $english !== '' && strtolower($request->getHost()) === $english ? Currency::USD : Currency::EUR);
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($this->chosen !== null && $event->isMainRequest()) {
            $event->getResponse()->headers->setCookie(Cookie::create(Currency::COOKIE, $this->chosen, new \DateTimeImmutable('+90 days'), '/', null, null, false, Cookie::SAMESITE_LAX));
            $this->chosen = null;
        }
    }
}

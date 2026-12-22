<?php

namespace App\EventSubscriber;

use App\Payment\Offer;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Keeps the offer a link chose (?offer=deal, ?offer=trial) for 90 days; ?offer=default forgets it. See App\Payment\Offer. */
final class OfferSubscriber implements EventSubscriberInterface
{
    private ?string $chosen = null;

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => [['onRequest', 20]], KernelEvents::RESPONSE => [['onResponse', 0]]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $asked = $event->isMainRequest() ? Offer::fromQuery($request) : null;
        if ($asked !== null) {
            $this->chosen = $asked;
            $request->attributes->set('_offer', $asked === Offer::DEFAULT ? null : $asked);
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($this->chosen === null || !$event->isMainRequest()) {
            return;
        }
        $headers = $event->getResponse()->headers;
        if ($this->chosen === Offer::DEFAULT) {
            $headers->clearCookie(Offer::COOKIE, '/');
        } else {
            $headers->setCookie(Cookie::create(Offer::COOKIE, $this->chosen, new \DateTimeImmutable('+90 days'), '/', null, null, false, Cookie::SAMESITE_LAX));
        }
        $this->chosen = null;
    }
}

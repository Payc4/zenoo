<?php

namespace App\Twig;

use App\Tracking\Funnel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** tracking_config() for public/consent.js; tracking_events() hands over server-side steps once. */
final class TrackingExtension extends AbstractExtension
{
    public function __construct(
        private readonly RequestStack $requests,
        #[Autowire('%env(default::TRACKING_GA4_ID)%')] private readonly ?string $ga4,
        #[Autowire('%env(default::TRACKING_META_PIXEL_ID)%')] private readonly ?string $pixel,
        #[Autowire('%env(default::TRACKING_HOTJAR_ID)%')] private readonly ?string $hotjar = null,
        #[Autowire('%env(default:app.tracking.contentsquare_default:TRACKING_CONTENTSQUARE_ID)%')] private readonly ?string $contentsquare = null,
        #[Autowire('%kernel.project_dir%')] private readonly ?string $projectDir = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('tracking_config', [$this, 'config']),
            new TwigFunction('tracking_events', [$this, 'events']),
            new TwigFunction('public_version', [$this, 'publicVersion']),
        ];
    }

    /** A short hash of a file in public/ for ?v=, so browsers fetch it again after a deploy changes it. */
    public function publicVersion(string $file): string
    {
        static $hashes = [];
        $path = rtrim((string) $this->projectDir, '/') . '/public/' . ltrim($file, '/');

        return $hashes[$path] ??= (is_file($path) ? substr(md5_file($path), 0, 8) : '0');
    }

    public function config(): array
    {
        // Hotjar (heatmaps, recordings) counts as analytics: it loads only once that is allowed.
        $hotjar = preg_match('/^\d{4,12}$/', (string) $this->hotjar) ? (int) $this->hotjar : null;
        // Contentsquare (heatmaps, session replay) is analytics too. Its tag ID is a short hex string;
        // TRACKING_CONTENTSQUARE_ID=off switches it off.
        $contentsquare = preg_match('/^[0-9a-f]{8,20}$/', strtolower(trim((string) $this->contentsquare))) ? strtolower(trim((string) $this->contentsquare)) : null;
        return ['ga4' => $this->ga4 ?: null, 'pixel' => $this->pixel ?: null, 'hotjar' => $hotjar, 'contentsquare' => $contentsquare, 'pixelEvents' => Funnel::PIXEL_EVENTS];
    }

    /** @return list<string> */
    public function events(): array
    {
        $session = $this->requests->getMainRequest()?->hasSession() ? $this->requests->getMainRequest()->getSession() : null;
        if (!$session || !$session->has('zn_pending_events')) {
            return [];
        }
        $events = $session->get('zn_pending_events', []);
        $session->remove('zn_pending_events');
        return $events;
    }
}

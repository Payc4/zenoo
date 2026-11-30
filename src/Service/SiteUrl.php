<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The site's address for a member, used in emails and anywhere a link is made outside a visit:
 * APP_URL (app.zenoo.lt) for Lithuanian, APP_URL_EN (app.zenoo.com) for English, Ukrainian and
 * Polish when it's set. Each address opens in its own language (LocaleSubscriber), so a link in an
 * email lands on the right one. Without APP_URL_EN everyone gets APP_URL.
 */
final class SiteUrl
{
    public function __construct(
        #[Autowire('%app.url%')] private readonly string $main,
        #[Autowire('%env(default::APP_URL_EN)%')] private readonly ?string $english = null,
    ) {
    }

    public function for(?string $locale): string
    {
        $english = rtrim(trim((string) $this->english), '/');
        if ($locale !== 'lt' && $english !== '') {
            return $english;
        }

        return $this->main();
    }

    public function main(): string
    {
        return rtrim($this->main, '/');
    }

    /** $value with any link to the main address moved to $locale's address (strings and nested arrays). */
    public function rebase(mixed $value, ?string $locale): mixed
    {
        $from = $this->main();
        $to = $this->for($locale);
        if ($from === $to) {
            return $value;
        }
        $fromHost = preg_replace('#^https?://#', '', $from);
        $toHost = preg_replace('#^https?://#', '', $to);
        $swap = static fn (string $s): string => str_replace([$from, $fromHost], [$to, $toHost], $s);
        if (\is_string($value)) {
            return $swap($value);
        }
        if (\is_array($value)) {
            array_walk_recursive($value, static function (&$v) use ($swap): void {
                if (\is_string($v)) {
                    $v = $swap($v);
                }
            });
        }

        return $value;
    }
}

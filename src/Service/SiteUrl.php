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

    /**
     * $value with every link to either address (main or English) moved to $locale's address, in
     * strings and nested arrays. Links made while visiting the other address (a Lithuanian member
     * asking for a reset link on app.myzenoo.com) still open on the member's own address.
     */
    public function rebase(mixed $value, ?string $locale): mixed
    {
        $to = $this->for($locale);
        $toHost = self::host($to);
        $hosts = array_values(array_unique(array_filter(
            [self::host($this->main()), self::host(rtrim(trim((string) $this->english), '/'))],
            fn (string $h) => $h !== '' && $h !== $toHost,
        )));
        if ($hosts === []) {
            return $value;
        }
        usort($hosts, fn ($a, $b) => \strlen($b) <=> \strlen($a));
        $pattern = '#(https?://)?(?<![\w.-])(' . implode('|', array_map(fn ($h) => preg_quote($h, '#'), $hosts)) . ')(?![\w-])#i';
        $swap = static fn (string $s): string => preg_replace_callback($pattern, fn ($m) => $m[1] !== '' ? $to : $toHost, $s);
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

    private static function host(string $url): string
    {
        return strtolower((string) preg_replace('#^https?://#i', '', $url));
    }
}

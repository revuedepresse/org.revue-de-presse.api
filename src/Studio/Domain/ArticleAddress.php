<?php
declare(strict_types=1);

namespace App\Studio\Domain;

final class ArticleAddress
{
    private const TRACKING = '/\A(?:utm_|at_|mtm_|pk_|xtor|fbclid|gclid|mc_|ref\z|origin\z|cmp\z|smid\z|srnd\z|smtyp\z|s_cid\z)/i';

    /** What two addresses of one article have in common, or null for what is not a web address. */
    public static function normalised(string $address): ?string
    {
        $parts = parse_url(trim($address));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($parts === false || !isset($parts['host']) || !in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $host = (string) preg_replace('/\A(?:www|m|amp)\./', '', strtolower($parts['host']));
        $kept = array_filter(
            explode('&', $parts['query'] ?? ''),
            static fn (string $pair): bool => $pair !== '' && preg_match(self::TRACKING, $pair) !== 1,
        );
        sort($kept);

        return $host . rtrim($parts['path'] ?? '', '/') . ($kept === [] ? '' : '?' . implode('&', $kept));
    }
}

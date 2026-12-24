<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Repository\CacheKey;

use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;

/**
 * Every key one day of highlights can be cached under.
 *
 * A key is a sha1 over the whole query, so it cannot be read back into a day.
 * Dropping a day therefore means enumerating the queries that reach that day
 * and hashing them the way the endpoint does.
 */
final class HighlightCacheKeys
{
    /**
     * The page sizes callers ask for: 3 the Bluesky thread, 10 the site and
     * LinkedIn, 25 the endpoint's own default. A size nobody asks for has no
     * key, and a size asked for and not listed here survives a bust.
     */
    public const PAGE_SIZES = [3, 10, 25];

    /**
     * The filters every caller sends. They are part of the key, so a bust
     * that assumed others would address nothing that exists.
     */
    private const FILTERS = [
        'distinctSources' => 1,
        'includeRetweets' => 0,
        'excludeMedia'    => 1,
    ];

    /**
     * @param  array<int, int>   $pageSizes
     * @return array<int, string>
     */
    public static function ofDay(
        string $day,
        ?PublisherList $only = null,
        array $pageSizes = self::PAGE_SIZES,
    ): array {
        $lists = $only instanceof PublisherList ? [$only] : PublisherList::cases();
        $keys  = [];

        foreach ($lists as $list) {
            foreach (Ranking::cases() as $ranking) {
                foreach ($pageSizes as $size) {
                    foreach (self::queriesFor($day, $list, $ranking, (int) $size) as $query) {
                        foreach (HighlightCacheKey::PREFIXES as $prefix) {
                            $keys[$prefix . HighlightCacheKey::from($query)] = true;
                        }
                    }
                }
            }
        }

        return array_keys($keys);
    }

    /**
     * The two readings of one day that differ only in how the ranking was
     * reached. Asking for a ranking by name and letting it default are not
     * the same query: a defaulted one also carries the fallback the endpoint
     * adds behind it, and the fallback is part of the key. A bust that
     * emitted only the named form would miss precisely the reading a visitor
     * gets.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function queriesFor(string $day, PublisherList $list, Ranking $ranking, int $size): array
    {
        $when = self::startOfDay($day);

        $named = self::FILTERS + [
            'startDate'    => $when,
            'endDate'      => $when,
            'itemsPerPage' => $size,
            'list'         => $list,
            'ranking'      => $ranking,
        ];

        if ($ranking === Ranking::FirstSighting) {
            return [$named];
        }

        return [$named, $named + ['rankingFallback' => Ranking::FirstSighting]];
    }

    /**
     * The endpoint parses a day into Europe/Paris at one minute past midnight,
     * and the key keeps the date down to the hour. Any other moment of the
     * same day hashes to a key nothing was ever written under.
     */
    private static function startOfDay(string $day): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($day, new \DateTimeZone('Europe/Paris')))->setTime(0, 1);
    }
}

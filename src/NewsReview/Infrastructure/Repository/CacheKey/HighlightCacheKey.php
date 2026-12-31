<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Repository\CacheKey;

use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;

final class HighlightCacheKey
{
    /**
     * A running day and a settled one are never the same reading, so they
     * never share a keyspace. Both prefixes live here rather than where the
     * endpoint writes them, because dropping a reading means addressing the
     * same key the endpoint wrote.
     */
    public const SETTLED_PREFIX = 'highlights:items:';
    public const LIVE_PREFIX = 'highlights:live:';

    /** Every keyspace a reading of the endpoint can be cached in. */
    public const PREFIXES = [self::SETTLED_PREFIX, self::LIVE_PREFIX];

    public static function settled(array $queryParams): string
    {
        return self::SETTLED_PREFIX . self::from($queryParams);
    }

    public static function live(array $queryParams): string
    {
        return self::LIVE_PREFIX . self::from($queryParams);
    }

    public static function from(array $queryParams): string
    {
        $list = $queryParams['list'] ?? PublisherList::FrenchMedia;
        $ranking = $queryParams['ranking'] ?? Ranking::FirstSighting;
        // A defaulted ranking may hold another ranking's posts on days it has
        // none, which a ranking asked for by name must never be served.
        $fallback = $queryParams['rankingFallback'] ?? null;

        // Encoded, not joined: no value can spell out another field.
        return sha1(json_encode([
            'start'    => self::dateHour($queryParams['startDate'] ?? null),
            'end'      => self::dateHour($queryParams['endDate'] ?? null),
            'items'    => (int) ($queryParams['itemsPerPage'] ?? 25),
            'rt'       => (bool) ($queryParams['includeRetweets'] ?? false),
            'media'    => !(bool) ($queryParams['excludeMedia'] ?? false),
            'ds'       => (bool) ($queryParams['distinctSources'] ?? false),
            'term'     => (string) ($queryParams['term'] ?? ''),
            'aggs'     => self::sorted($queryParams['selectedAggregates'] ?? []),
            'list'     => $list instanceof PublisherList ? $list->value : null,
            'ranking'  => $ranking instanceof Ranking ? $ranking->value : null,
            'fallback' => $fallback instanceof Ranking ? $fallback->value : null,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function dateHour(mixed $date): string
    {
        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d H');
        }

        return '';
    }

    /** @return list<string> */
    private static function sorted(array $values): array
    {
        $sorted = array_values(array_map('strval', $values));
        sort($sorted);

        return $sorted;
    }
}

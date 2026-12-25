<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Repository\CacheKey;

use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Infrastructure\Repository\CacheKey\HighlightCacheKey;
use App\NewsReview\Infrastructure\Repository\CacheKey\HighlightCacheKeys;
use PHPUnit\Framework\TestCase;

final class HighlightCacheKeysTest extends TestCase
{
    private const DAY = '2026-12-23';

    /**
     * The one that matters: a key nothing was written under drops nothing.
     * This builds the query the way the endpoint parses one — Europe/Paris,
     * one minute past midnight, the filters every caller sends — and asserts
     * the day's keys contain it.
     */
    public function test_a_day_covers_the_key_the_endpoint_writes(): void
    {
        $when = (new \DateTimeImmutable(self::DAY, new \DateTimeZone('Europe/Paris')))->setTime(0, 1);

        $served = HighlightCacheKey::settled([
            'startDate'       => $when,
            'endDate'         => $when,
            'itemsPerPage'    => 10,
            'distinctSources' => 1,
            'includeRetweets' => 0,
            'excludeMedia'    => 1,
            'list'            => PublisherList::FrenchMedia,
            'ranking'         => Ranking::FirstSighting,
        ]);

        self::assertContains($served, HighlightCacheKeys::ofDay(self::DAY));
    }

    /**
     * A ranking asked for by name and one left to the default are two
     * readings of the same day, and the defaulted one carries the fallback in
     * its key. Dropping only the named form leaves the reading a visitor gets.
     */
    public function test_a_defaulted_ranking_is_covered_beside_the_named_one(): void
    {
        $when = (new \DateTimeImmutable(self::DAY, new \DateTimeZone('Europe/Paris')))->setTime(0, 1);

        $query = [
            'startDate'       => $when,
            'endDate'         => $when,
            'itemsPerPage'    => 10,
            'distinctSources' => 1,
            'includeRetweets' => 0,
            'excludeMedia'    => 1,
            'list'            => PublisherList::FrenchMedia,
            'ranking'         => Ranking::EndOfDay,
        ];

        $keys = HighlightCacheKeys::ofDay(self::DAY);

        self::assertContains(HighlightCacheKey::settled($query), $keys);
        self::assertContains(
            HighlightCacheKey::settled($query + ['rankingFallback' => Ranking::FirstSighting]),
            $keys,
        );
    }

    public function test_both_keyspaces_are_covered(): void
    {
        $keys = HighlightCacheKeys::ofDay(self::DAY);

        foreach (HighlightCacheKey::PREFIXES as $prefix) {
            $under = array_filter($keys, static fn(string $key): bool => str_starts_with($key, $prefix));

            self::assertNotSame([], $under, sprintf('no key under %s', $prefix));
        }
    }

    public function test_one_list_covers_fewer_keys_than_every_list(): void
    {
        self::assertLessThan(
            count(HighlightCacheKeys::ofDay(self::DAY)),
            count(HighlightCacheKeys::ofDay(self::DAY, PublisherList::CoopMedias)),
        );
    }

    public function test_two_days_share_no_key(): void
    {
        self::assertSame(
            [],
            array_intersect(HighlightCacheKeys::ofDay(self::DAY), HighlightCacheKeys::ofDay('2026-12-22')),
        );
    }

    public function test_a_page_size_nobody_asks_for_is_not_covered(): void
    {
        $asked = HighlightCacheKeys::ofDay(self::DAY, null, [10]);

        self::assertSame([], array_intersect($asked, HighlightCacheKeys::ofDay(self::DAY, null, [25])));
    }

    public function test_no_key_is_emitted_twice(): void
    {
        $keys = HighlightCacheKeys::ofDay(self::DAY);

        self::assertSame(count($keys), count(array_unique($keys)));
    }
}

<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Console;

use App\NewsReview\Domain\Homepage\HomepageSnapshot;
use App\NewsReview\Domain\Snapshot\Filter\HighlightFilters;
use App\NewsReview\Domain\Snapshot\Filter\HighlightNormalizer;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Infrastructure\Console\WarmHomepageCommand;
use App\Tests\NewsReview\Infrastructure\Homepage\InMemoryHomepageStore;
use App\Tests\NewsReview\Infrastructure\Repository\InMemorySnapshotReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class WarmHomepageCommandTest extends TestCase
{
    private const TODAY       = '2026-12-21';
    private const DAY_BEFORE  = '2026-12-20';

    public function test_keeps_showing_the_day_before_until_today_has_enough(): void
    {
        // Early morning: a few posts in, nowhere near a top ten.
        $store = $this->warm(self::rows(3), self::rows(12));

        $snapshot = $store->read(PublisherList::FrenchMedia, Ranking::FirstSighting);

        self::assertInstanceOf(HomepageSnapshot::class, $snapshot);
        self::assertSame(self::DAY_BEFORE, $snapshot->day);
        self::assertCount(10, $snapshot->rows);
    }

    public function test_shows_today_once_it_has_enough(): void
    {
        $store = $this->warm(self::rows(10), self::rows(12));

        $snapshot = $store->read(PublisherList::FrenchMedia, Ranking::FirstSighting);

        self::assertInstanceOf(HomepageSnapshot::class, $snapshot);
        self::assertSame(self::TODAY, $snapshot->day);
    }

    public function test_one_short_is_still_the_day_before(): void
    {
        $store = $this->warm(self::rows(9), self::rows(12));

        self::assertSame(self::DAY_BEFORE, $store->read(PublisherList::FrenchMedia, Ranking::FirstSighting)?->day);
    }

    public function test_an_empty_pair_of_days_leaves_what_is_stored_alone(): void
    {
        $store = new InMemoryHomepageStore();
        $store->write(
            PublisherList::FrenchMedia,
            Ranking::FirstSighting,
            $held = new HomepageSnapshot('2026-12-19', new \DateTimeImmutable(), self::rows(10)),
        );

        $this->runWith($store, self::rows(0), self::rows(0));

        self::assertSame($held, $store->read(PublisherList::FrenchMedia, Ranking::FirstSighting));
    }

    public function test_stores_no_more_than_the_page_shows(): void
    {
        $store = $this->warm(self::rows(25), self::rows(12));

        $snapshot = $store->read(PublisherList::FrenchMedia, Ranking::FirstSighting);

        self::assertSame(self::TODAY, $snapshot?->day);
        self::assertCount(10, $snapshot->rows);
    }

    public function test_counts_a_source_once_as_the_site_asks(): void
    {
        // Twelve posts, but from two accounts: not a ranking of twelve.
        $repeated = array_map(
            static function (array $row, int $n): array {
                $row['screen_name'] = 'author' . ($n % 2);

                return $row;
            },
            self::rows(12),
            range(0, 11),
        );

        $store = $this->warm($repeated, self::rows(12));

        $snapshot = $store->read(PublisherList::FrenchMedia, Ranking::FirstSighting);

        // Today collapsed to two sources, so the day before is served instead.
        self::assertSame(self::DAY_BEFORE, $snapshot?->day);
    }

    public function test_a_lower_minimum_lets_today_through_sooner(): void
    {
        $store = $this->warm(self::rows(3), self::rows(12), ['--minimum' => '3']);

        self::assertSame(self::TODAY, $store->read(PublisherList::FrenchMedia, Ranking::FirstSighting)?->day);
    }

    /** @param array<int, array<string, mixed>> $today */
    private function warm(array $today, array $dayBefore, array $options = []): InMemoryHomepageStore
    {
        $store = new InMemoryHomepageStore();
        $this->runWith($store, $today, $dayBefore, $options);

        return $store;
    }

    /** @param array<int, array<string, mixed>> $today */
    private function runWith(InMemoryHomepageStore $store, array $today, array $dayBefore, array $options = []): void
    {
        $reader = new InMemorySnapshotReader([
            self::TODAY      => ['statuses' => $today],
            self::DAY_BEFORE => ['statuses' => $dayBefore],
        ]);

        $command = new WarmHomepageCommand($reader, new HighlightFilters(), new HighlightNormalizer(), $store);

        (new CommandTester($command))->execute(['--day' => self::TODAY, '--list' => 'fr'] + $options);
    }

    /** @return array<int, array<string, mixed>> */
    private static function rows(int $count): array
    {
        if ($count < 1) {
            return [];
        }

        return array_map(
            static fn(int $n): array => [
                'screen_name'         => 'author' . $n,
                'reposts'             => 10 - $n,
                'likes'               => 20 - $n,
                'text'                => 'post ' . $n,
                'publication_id'      => 'at://did/x/p' . $n,
                'publicationDateTime' => '2026-12-21T10:00:00+01:00',
            ],
            range(1, $count),
        );
    }
}

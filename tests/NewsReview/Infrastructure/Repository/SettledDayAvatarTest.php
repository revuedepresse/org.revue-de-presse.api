<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Repository;

use App\NewsReview\Domain\Snapshot\OutletAvatars;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;
use App\NewsReview\Infrastructure\Repository\SnapshotReaderShowingCurrentAvatars;
use PHPUnit\Framework\TestCase;

final class SettledDayAvatarTest extends TestCase
{
    /**
     * A snapshot is written once, the night its day closes, and the avatar
     * address it recorded dies whenever the outlet changes its picture. The
     * day's publications are a record; which picture an outlet shows today
     * is not, so it is read now rather than taken from the file.
     */
    public function test_an_outlet_s_current_avatar_replaces_the_one_recorded(): void
    {
        $reading = $this->reader(
            [['screen_name' => 'telerama.bsky.social', 'avatar_url' => 'https://cdn/retired', 'text' => 'x']],
            ['telerama.bsky.social' => 'https://cdn/current'],
        );

        $rows = $reading->read('2026-01-27');

        self::assertSame('https://cdn/current', $rows[0]['avatar_url']);
    }

    public function test_the_rest_of_the_record_is_left_exactly_as_it_was(): void
    {
        $reading = $this->reader(
            [['screen_name' => 'telerama.bsky.social', 'avatar_url' => 'https://cdn/retired', 'text' => 'x', 'likes' => 710]],
            ['telerama.bsky.social' => 'https://cdn/current'],
        );

        $rows = $reading->read('2026-01-27');

        self::assertSame('x', $rows[0]['text']);
        self::assertSame(710, $rows[0]['likes']);
    }

    public function test_the_recorded_address_stays_where_the_outlet_has_none(): void
    {
        $reading = $this->reader(
            [['screen_name' => 'unknown.example', 'avatar_url' => 'https://cdn/recorded']],
            [],
        );

        self::assertSame('https://cdn/recorded', $reading->read('2026-01-27')[0]['avatar_url']);
    }

    public function test_an_outlet_whose_avatar_is_blank_does_not_erase_the_recorded_one(): void
    {
        $reading = $this->reader(
            [['screen_name' => 'telerama.bsky.social', 'avatar_url' => 'https://cdn/recorded']],
            ['telerama.bsky.social' => '   '],
        );

        self::assertSame('https://cdn/recorded', $reading->read('2026-01-27')[0]['avatar_url']);
    }

    public function test_a_day_with_no_publications_asks_for_no_avatars(): void
    {
        $avatars = new class implements OutletAvatars {
            public int $asked = 0;

            public function currentFor(array $handles): array
            {
                ++$this->asked;

                return [];
            }
        };

        $reading = new SnapshotReaderShowingCurrentAvatars($this->snapshot([]), $avatars);

        self::assertSame([], $reading->read('2026-01-27'));
        self::assertSame(0, $avatars->asked);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, string>            $current
     */
    private function reader(array $rows, array $current): SnapshotReaderShowingCurrentAvatars
    {
        $avatars = new class($current) implements OutletAvatars {
            /** @param array<string, string> $current */
            public function __construct(private readonly array $current)
            {
            }

            public function currentFor(array $handles): array
            {
                return array_intersect_key($this->current, array_flip($handles));
            }
        };

        return new SnapshotReaderShowingCurrentAvatars($this->snapshot($rows), $avatars);
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function snapshot(array $rows): SnapshotReader
    {
        return new class($rows) implements SnapshotReader {
            /** @param array<int, array<string, mixed>> $rows */
            public function __construct(private readonly array $rows)
            {
            }

            public function read(
                string $date,
                PublisherList $list = PublisherList::FrenchMedia,
                Ranking $ranking = Ranking::FirstSighting,
            ): array {
                return $this->rows;
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Repository;

use App\NewsReview\Domain\Picture\SketchedRecords;
use App\NewsReview\Domain\Snapshot\PostPictures;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;
use App\NewsReview\Infrastructure\Repository\SnapshotReaderShowingPictures;
use App\Tests\NewsReview\Infrastructure\Picture\HeldSketches;
use PHPUnit\Framework\TestCase;

final class SettledDayPicturesTest extends TestCase
{
    /**
     * @param array<int, array<string, mixed>> $records
     */
    private function dayOf(array $records): SnapshotReader
    {
        return new class($records) implements SnapshotReader {
            /** @param array<int, array<string, mixed>> $records */
            public function __construct(private readonly array $records)
            {
            }

            public function read(
                string $date,
                PublisherList $list = PublisherList::FrenchMedia,
                Ranking $ranking = Ranking::FirstSighting,
            ): array {
                return $this->records;
            }
        };
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $byPublication
     */
    private function picturesOf(array $byPublication, ?array &$asked = null): PostPictures
    {
        return new class($byPublication, $asked) implements PostPictures {
            /** @param array<string, array<int, array<string, mixed>>> $byPublication */
            public function __construct(
                private readonly array $byPublication,
                private ?array &$asked,
            ) {
            }

            public function forPublications(array $publicationIds): array
            {
                $this->asked = $publicationIds;

                return array_intersect_key($this->byPublication, array_flip($publicationIds));
            }
        };
    }

    public function test_a_settled_day_shows_the_pictures_its_posts_carried(): void
    {
        $picture = [['thumb' => 'https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:a/one',
                     'full' => 'https://cdn.bsky.app/img/feed_fullsize/plain/did:plc:a/one',
                     'alt' => '', 'kind' => 'picture', 'width' => 1000, 'height' => 666]];

        $reader = new SnapshotReaderShowingPictures(
            $this->dayOf([['publication_id' => 'p1', 'text' => 'un texte']]),
            $this->picturesOf(['p1' => $picture]),
            new SketchedRecords(new HeldSketches()),
        );

        $seen = $reader->read('2026-01-27');

        self::assertSame($picture, $seen[0]['illustrations']);
        self::assertSame('un texte', $seen[0]['text'], 'the record it was written with is kept');
    }

    public function test_a_picture_is_served_with_the_sketch_held_for_it(): void
    {
        $reader = new SnapshotReaderShowingPictures(
            $this->dayOf([['publication_id' => 'p1']]),
            $this->picturesOf(['p1' => [['thumb' => 'one', 'alt' => 'un dessin'], ['thumb' => 'two']]]),
            new SketchedRecords(new HeldSketches(['one' => '1fff'])),
        );

        self::assertSame(
            [['thumb' => 'one', 'alt' => 'un dessin', 'sketch' => '1fff'], ['thumb' => 'two']],
            $reader->read('2026-01-27')[0]['illustrations'],
        );
    }

    public function test_a_post_that_carried_none_is_served_without_pictures(): void
    {
        $reader = new SnapshotReaderShowingPictures(
            $this->dayOf([['publication_id' => 'p1', 'text' => 'un texte']]),
            $this->picturesOf([]),
            new SketchedRecords(new HeldSketches()),
        );

        self::assertSame([], $reader->read('2026-01-27')[0]['illustrations']);
    }

    public function test_an_empty_day_asks_for_no_pictures(): void
    {
        $asked = null;
        $reader = new SnapshotReaderShowingPictures($this->dayOf([]), $this->picturesOf([], $asked), new SketchedRecords(new HeldSketches()));

        self::assertSame([], $reader->read('2026-01-27'));
        self::assertNull($asked, 'a day with no posts should ask the database nothing');
    }
}

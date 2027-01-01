<?php

declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Repository;

use App\NewsReview\Domain\Picture\SketchedRecords;
use App\NewsReview\Domain\Snapshot\PostPictures;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;

/**
 * A day that has closed is read from the snapshot written that night, and
 * those files record no pictures. What each post showed is still held with
 * the post, so it is read now and put back beside the record.
 */
final class SnapshotReaderShowingPictures implements SnapshotReader
{
    public function __construct(
        private readonly SnapshotReader $snapshots,
        private readonly PostPictures $pictures,
        private readonly SketchedRecords $sketched,
    ) {
    }

    /**
     * @return array<int|string, mixed>
     */
    public function read(
        string $date,
        PublisherList $list = PublisherList::FrenchMedia,
        Ranking $ranking = Ranking::FirstSighting,
    ): array {
        $records = $this->snapshots->read($date, $list, $ranking);

        if ($records === []) {
            return $records;
        }

        $ids = [];

        foreach ($records as $record) {
            $id = (string) ($record['publication_id'] ?? '');

            if ($id !== '') {
                $ids[] = $id;
            }
        }

        $shown = $ids === [] ? [] : $this->pictures->forPublications(array_values(array_unique($ids)));

        foreach ($records as $at => $record) {
            $records[$at]['illustrations'] = $shown[(string) ($record['publication_id'] ?? '')] ?? [];
        }

        return $this->sketched->of($records);
    }
}

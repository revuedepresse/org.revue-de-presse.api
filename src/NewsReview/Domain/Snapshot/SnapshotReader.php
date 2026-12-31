<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Snapshot;

interface SnapshotReader
{
    /**
     * @return array<int|string, mixed> empty for a day that has nothing stored
     *
     * @throws SnapshotsUnavailable when the stored days cannot be read
     */
    public function read(
        string $date,
        PublisherList $list = PublisherList::FrenchMedia,
        Ranking $ranking = Ranking::FirstSighting,
    ): array;
}

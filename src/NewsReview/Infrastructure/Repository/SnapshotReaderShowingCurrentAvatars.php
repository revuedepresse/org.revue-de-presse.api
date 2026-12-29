<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Repository;

use App\NewsReview\Domain\Snapshot\OutletAvatars;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;

/**
 * A settled day, shown with each outlet's avatar as it is now.
 *
 * What a day's publications said, and how they were received, is a record
 * and is read from the file unchanged. Which picture an outlet shows is
 * not: it changes whenever the outlet changes it, and the address recorded
 * the night the day closed stops answering from that moment.
 */
final class SnapshotReaderShowingCurrentAvatars implements SnapshotReader
{
    public function __construct(
        private readonly SnapshotReader $snapshots,
        private readonly OutletAvatars $avatars,
    ) {
    }

    public function read(
        string $date,
        PublisherList $list = PublisherList::FrenchMedia,
        Ranking $ranking = Ranking::FirstSighting,
    ): array {
        $rows = $this->snapshots->read($date, $list, $ranking);

        if ($rows === []) {
            return $rows;
        }

        $handles = [];

        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['screen_name'] ?? null)) {
                $handles[$row['screen_name']] = true;
            }
        }

        if ($handles === []) {
            return $rows;
        }

        $current = $this->avatars->currentFor(array_keys($handles));

        foreach ($rows as $at => $row) {
            if (!is_array($row) || !is_string($row['screen_name'] ?? null)) {
                continue;
            }

            $now = trim($current[$row['screen_name']] ?? '');

            // An outlet we hold no address for keeps the one recorded: the
            // day's own address is a worse answer than a current one and a
            // better answer than none.
            if ($now === '') {
                continue;
            }

            $rows[$at]['avatar_url'] = $now;
        }

        return $rows;
    }
}

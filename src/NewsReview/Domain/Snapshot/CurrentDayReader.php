<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Snapshot;

/**
 * The day that is still running, ranked as it stands.
 *
 * A settled day is read from what was stored when it ended; a running one has
 * nothing stored yet, and its counters move, so it is read where they are.
 */
interface CurrentDayReader
{
    /**
     * @return list<array<string, mixed>> rows ordered as the ranking puts them
     */
    public function read(string $day, PublisherList $list): array;
}

<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Replay;

use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;

interface RankingFrameStore
{
    /** False when the ranking is unchanged since the last frame and nothing was written. */
    public function record(PublisherList $list, Ranking $ranking, RankingFrame $frame): bool;

    /** The frame in force at $moment: the most recent one at or before it. */
    public function at(PublisherList $list, Ranking $ranking, \DateTimeImmutable $moment): ?RankingFrame;

    public function latest(PublisherList $list, Ranking $ranking): ?RankingFrame;

    /**
     * One publication's places and counts over a window, oldest first. A
     * moment absent from the result is one where it held no place at all.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * The moments first place changed hands, oldest first. A frame that only
     * reorders the places below the lead, or only ticks counters, is not one.
     *
     * @return array<int, \DateTimeImmutable>
     */
    public function leadChanges(
        PublisherList $list,
        Ranking $ranking,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array;

    public function trajectory(
        PublisherList $list,
        Ranking $ranking,
        string $publicationId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array;
}

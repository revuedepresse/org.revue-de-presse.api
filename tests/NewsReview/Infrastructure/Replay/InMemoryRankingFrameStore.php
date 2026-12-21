<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Replay;

use App\NewsReview\Domain\Replay\RankingFrame;
use App\NewsReview\Domain\Replay\RankingFrameStore;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;

final class InMemoryRankingFrameStore implements RankingFrameStore
{
    /** @var array<string, array<int, RankingFrame>> */
    public array $recorded = [];

    public function record(PublisherList $list, Ranking $ranking, RankingFrame $frame): bool
    {
        if ($frame->places === []) {
            return false;
        }

        $previous = $this->latest($list, $ranking);
        if ($previous !== null && $previous->signature() === $frame->signature()) {
            return false;
        }

        $this->recorded[$this->key($list, $ranking)][] = $frame;

        return true;
    }

    public function at(PublisherList $list, Ranking $ranking, \DateTimeImmutable $moment): ?RankingFrame
    {
        $held = array_filter(
            $this->recorded[$this->key($list, $ranking)] ?? [],
            static fn (RankingFrame $frame): bool => $frame->snapshotAt <= $moment,
        );

        return $held === [] ? null : $held[array_key_last($held)];
    }

    public function latest(PublisherList $list, Ranking $ranking): ?RankingFrame
    {
        $held = $this->recorded[$this->key($list, $ranking)] ?? [];

        return $held === [] ? null : $held[array_key_last($held)];
    }

    public function leadChanges(
        PublisherList $list,
        Ranking $ranking,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        $moments = [];
        $leader = null;
        foreach ($this->recorded[$this->key($list, $ranking)] ?? [] as $frame) {
            if ($frame->snapshotAt < $from || $frame->snapshotAt > $to || $frame->places === []) {
                continue;
            }

            $holding = $frame->places[0]->publicationId;
            if ($holding !== $leader) {
                $moments[] = $frame->snapshotAt;
                $leader = $holding;
            }
        }

        return $moments;
    }

    public function trajectory(
        PublisherList $list,
        Ranking $ranking,
        string $publicationId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        $points = [];
        foreach ($this->recorded[$this->key($list, $ranking)] ?? [] as $frame) {
            if ($frame->snapshotAt < $from || $frame->snapshotAt > $to) {
                continue;
            }

            foreach ($frame->places as $place) {
                if ($place->publicationId === $publicationId) {
                    $points[] = [
                        'snapshotAt' => $frame->snapshotAt->format(\DateTimeInterface::ATOM),
                        'place'      => $place->place,
                        'reposts'    => $place->reposts,
                        'likes'      => $place->likes,
                    ];
                }
            }
        }

        return $points;
    }

    private function key(PublisherList $list, Ranking $ranking): string
    {
        return $list->value . ':' . $ranking->value;
    }
}

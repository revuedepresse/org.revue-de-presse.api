<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Replay;

final readonly class RankingFrame
{
    /** @param array<int, RankingPlace> $places ordered by place, ascending */
    public function __construct(
        public \DateTimeImmutable $snapshotAt,
        /** The publication day being ranked, which near midnight is not the day $snapshotAt falls in. */
        public string $day,
        public array $places,
        /** 'served' was recorded from the page; 'rebuilt' was reconstructed from measurement history. */
        public string $source = 'served',
    ) {
    }

    public function signature(): string
    {
        return implode('|', array_map(static fn (RankingPlace $place): string => $place->signature(), $this->places));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'snapshotAt' => $this->snapshotAt->format(\DateTimeInterface::ATOM),
            'day'        => $this->day,
            'source'     => $this->source,
            'places'     => array_map(static fn (RankingPlace $place): array => $place->toArray(), $this->places),
        ];
    }
}

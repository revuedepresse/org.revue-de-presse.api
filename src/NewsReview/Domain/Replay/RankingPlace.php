<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Replay;

final readonly class RankingPlace
{
    public function __construct(
        /** 1 to 10. */
        public int $place,
        public string $publicationId,
        public int $reposts,
        public int $likes,
    ) {
    }

    /** What has to differ for a frame to be worth recording. */
    public function signature(): string
    {
        return sprintf('%d:%s:%d:%d', $this->place, $this->publicationId, $this->reposts, $this->likes);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'place'         => $this->place,
            'publicationId' => $this->publicationId,
            'reposts'       => $this->reposts,
            'likes'         => $this->likes,
        ];
    }
}

<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Homepage;

/**
 * One homepage payload as it was computed: the day it describes, when it was
 * computed, and the rows to serve. Rows are HighlightDto arrays — the shape a
 * provider hands back — so serving one runs no query.
 */
final readonly class HomepageSnapshot
{
    /** @param array<int, array<string, mixed>> $rows */
    public function __construct(
        public string $day,
        public \DateTimeImmutable $computedAt,
        public array $rows,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'day'        => $this->day,
            'computedAt' => $this->computedAt->format(\DateTimeInterface::ATOM),
            'rows'       => $this->rows,
        ];
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): ?self
    {
        $day  = $raw['day'] ?? null;
        $rows = $raw['rows'] ?? null;
        if (!is_string($day) || $day === '' || !is_array($rows)) {
            return null;
        }

        try {
            $computedAt = new \DateTimeImmutable((string) ($raw['computedAt'] ?? 'now'));
        } catch (\Throwable) {
            return null;
        }

        return new self($day, $computedAt, array_values($rows));
    }
}

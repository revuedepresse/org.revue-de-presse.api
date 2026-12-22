<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Repository;

use App\NewsReview\Domain\Snapshot\CurrentDayReader;
use App\NewsReview\Domain\Snapshot\PublisherList;

/**
 * Rows for the day in progress, keyed by day then publisher list value.
 *
 * @phpstan-type Rows list<array<string, mixed>>
 */
final class InMemoryCurrentDayReader implements CurrentDayReader
{
    /** @param array<string, array<string, list<array<string, mixed>>>> $rowsByDay */
    public function __construct(private readonly array $rowsByDay = [])
    {
    }

    public function read(string $day, PublisherList $list): array
    {
        return $this->rowsByDay[$day][$list->value] ?? [];
    }
}

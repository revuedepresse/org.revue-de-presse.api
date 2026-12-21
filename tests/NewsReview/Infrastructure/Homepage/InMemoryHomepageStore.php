<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Homepage;

use App\NewsReview\Domain\Homepage\HomepageSnapshot;
use App\NewsReview\Domain\Homepage\HomepageStore;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;

final class InMemoryHomepageStore implements HomepageStore
{
    /** @var array<string, HomepageSnapshot> */
    private array $held = [];

    public int $reads = 0;

    public function read(PublisherList $list, Ranking $ranking): ?HomepageSnapshot
    {
        ++$this->reads;

        return $this->held[$list->value . ':' . $ranking->value] ?? null;
    }

    public function write(PublisherList $list, Ranking $ranking, HomepageSnapshot $snapshot): void
    {
        $this->held[$list->value . ':' . $ranking->value] = $snapshot;
    }
}

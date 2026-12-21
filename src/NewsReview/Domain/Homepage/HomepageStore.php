<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Homepage;

use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;

/**
 * Where the homepage's precomputed payload lives. Reading never computes: a
 * store that holds nothing answers null, and the caller serves nothing rather
 * than reaching for the database on a visitor's request.
 */
interface HomepageStore
{
    public function read(PublisherList $list, Ranking $ranking): ?HomepageSnapshot;

    public function write(PublisherList $list, Ranking $ranking, HomepageSnapshot $snapshot): void;
}

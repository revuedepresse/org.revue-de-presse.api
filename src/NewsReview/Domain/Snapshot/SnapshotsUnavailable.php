<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Snapshot;

/** The stored days cannot be read, which says nothing of whether a day has posts. */
final class SnapshotsUnavailable extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The stored days cannot be read.');
    }
}

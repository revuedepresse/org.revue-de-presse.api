<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Snapshot;

/**
 * Where an outlet's avatar is now, as opposed to where it was when a day
 * was recorded.
 */
interface OutletAvatars
{
    /**
     * @param array<int, string> $handles
     *
     * @return array<string, string> the address each handle's avatar is at,
     *                               for those that have one
     */
    public function currentFor(array $handles): array;
}

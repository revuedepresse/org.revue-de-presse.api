<?php

declare(strict_types=1);

namespace App\NewsReview\Domain\Snapshot;

interface PostPictures
{
    /**
     * @param array<int, string> $publicationIds
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function forPublications(array $publicationIds): array;
}

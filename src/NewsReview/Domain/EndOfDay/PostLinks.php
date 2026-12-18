<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\EndOfDay;

interface PostLinks
{
    /**
     * @param list<string> $uris
     *
     * @return array<string, list<string>>
     */
    public function linksByUri(array $uris): array;
}

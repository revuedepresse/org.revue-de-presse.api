<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Publication;

/**
 * The link card each of a set of posts carries, when it carries one.
 */
interface LinkCards
{
    /**
     * @param  list<string>            $publicationIds at:// URIs
     * @return array<string, LinkCard> keyed by publication id; a post with no
     *                                 card is absent rather than null
     */
    public function of(array $publicationIds): array;
}

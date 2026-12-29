<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Publication;

use App\NewsReview\Domain\Publication\LinkCard;
use App\NewsReview\Domain\Publication\LinkCards;

final class InMemoryLinkCards implements LinkCards
{
    /** @param array<string, LinkCard> $cards */
    public function __construct(private readonly array $cards = [])
    {
    }

    /**
     * @param  list<string>            $publicationIds
     * @return array<string, LinkCard>
     */
    public function of(array $publicationIds): array
    {
        return array_intersect_key($this->cards, array_flip($publicationIds));
    }
}

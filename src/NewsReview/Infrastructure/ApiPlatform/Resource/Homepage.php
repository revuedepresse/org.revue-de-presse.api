<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use App\NewsReview\Domain\Model\HighlightDto;
use App\NewsReview\Infrastructure\ApiPlatform\State\HomepageCollectionProvider;

#[ApiResource(
    shortName: 'Homepage',
    operations: [
        new GetCollection(
            uriTemplate: '/homepage',
            // The homepage shows one top 10. There is no page two to ask for,
            // and no filter: the whole point is that every request asks the
            // same question, so one precomputed answer serves all of them.
            paginationEnabled: false,
            cacheHeaders: [
                'max_age'        => 3600,
                'shared_max_age' => 3600,
                'public'         => true,
                'vary'           => ['Accept', 'Authorization'],
            ],
            security: 'is_granted("ROLE_USER")',
            provider: HomepageCollectionProvider::class,
            output: HighlightDto::class,
        ),
    ],
)]
final class Homepage
{
}

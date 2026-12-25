<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use App\NewsReview\Domain\Model\PublisherListDto;
use App\NewsReview\Infrastructure\ApiPlatform\State\PublisherListCollectionProvider;

#[ApiResource(
    shortName: 'PublisherList',
    operations: [
        new GetCollection(
            uriTemplate: '/publisher-lists',
            paginationEnabled: false,
            cacheHeaders: [
                'max_age'        => 3600,
                'shared_max_age' => 3600,
                'public'         => true,
                'vary'           => ['Accept', 'Authorization'],
            ],
            security: 'is_granted("ROLE_USER")',
            provider: PublisherListCollectionProvider::class,
            output: PublisherListDto::class,
        ),
    ],
)]
final class PublisherLists
{
}

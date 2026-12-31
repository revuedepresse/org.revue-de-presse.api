<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\NewsReview\Domain\Publisher\VettedAccountDto;
use App\NewsReview\Infrastructure\ApiPlatform\State\VettedAccountCollectionProvider;
use App\NewsReview\Infrastructure\ApiPlatform\State\VettedAccountProcessor;

#[ApiResource(
    shortName: 'VettedAccount',
    operations: [
        new GetCollection(
            uriTemplate: '/vetted-accounts',
            paginationEnabled: false,
            // Answers differ per caller token and change the moment a vetting
            // run lands, so nothing downstream may hold a copy.
            cacheHeaders: [
                'max_age'        => 0,
                'shared_max_age' => 0,
                'public'         => false,
                'vary'           => ['Accept', 'Authorization'],
            ],
            security: 'is_granted("ROLE_USER")',
            provider: VettedAccountCollectionProvider::class,
            output: VettedAccountDto::class,
        ),
        new Post(
            uriTemplate: '/vetted-accounts',
            status: 200,
            security: 'is_granted("ROLE_MEMBER")',
            input: AccountVerdictBatch::class,
            processor: VettedAccountProcessor::class,
        ),
    ],
)]
final class VettedAccount
{
}

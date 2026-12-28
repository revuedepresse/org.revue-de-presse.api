<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\NewsReview\Domain\Publisher\VettedAccountDto;
use App\NewsReview\Infrastructure\Database\DbalVettedAccountStore;

/**
 * The accounts a caption may name. Only those judged to belong to their
 * publisher are served; a refusal is not a client's business.
 *
 * @implements ProviderInterface<VettedAccountDto>
 */
final readonly class VettedAccountCollectionProvider implements ProviderInterface
{
    public function __construct(private DbalVettedAccountStore $store)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): iterable
    {
        return $this->store->official();
    }
}

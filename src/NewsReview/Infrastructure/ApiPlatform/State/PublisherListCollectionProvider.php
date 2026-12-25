<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\NewsReview\Domain\Model\PublisherListDto;
use App\NewsReview\Domain\Snapshot\PublisherList;

/**
 * Every list this API serves, so a client can discover them rather than
 * restate them.
 *
 * @implements ProviderInterface<PublisherListDto>
 */
final class PublisherListCollectionProvider implements ProviderInterface
{
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): iterable
    {
        return array_map(
            static fn (PublisherList $list): PublisherListDto => new PublisherListDto(
                uid: $list->uid(),
                id: $list->value,
                default: $list === PublisherList::FrenchMedia,
            ),
            PublisherList::cases(),
        );
    }
}

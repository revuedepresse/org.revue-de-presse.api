<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\NewsReview\Domain\Publisher\AccountVerdict;
use App\NewsReview\Domain\Publisher\VettedAccountDto;
use App\NewsReview\Infrastructure\Database\DbalVettedAccountStore;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The accounts a caption may name. Only those judged to belong to their
 * publisher are served; a refusal is not a client's business.
 *
 * @implements ProviderInterface<VettedAccountDto>
 */
final readonly class VettedAccountCollectionProvider implements ProviderInterface
{
    use RefusesUnknownPlatform;

    public function __construct(private DbalVettedAccountStore $store)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): iterable
    {
        $platform = $context['filters']['platform'] ?? AccountVerdict::DEFAULT_PLATFORM;
        if (!is_string($platform)) {
            throw new BadRequestHttpException('platform takes a single name');
        }
        self::refuseUnknownPlatform($platform);

        return $this->store->official($platform);
    }
}

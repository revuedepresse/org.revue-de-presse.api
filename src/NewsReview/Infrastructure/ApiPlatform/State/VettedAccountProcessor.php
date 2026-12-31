<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Membership\Domain\Entity\Member;
use App\NewsReview\Domain\Publisher\AccountVerdict;
use App\NewsReview\Infrastructure\ApiPlatform\Resource\AccountVerdictBatch;
use App\NewsReview\Infrastructure\Database\DbalVettedAccountStore;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @implements ProcessorInterface<AccountVerdictBatch, array{recorded: int}>
 */
final readonly class VettedAccountProcessor implements ProcessorInterface
{
    use RefusesUnknownPlatform;

    public function __construct(
        private DbalVettedAccountStore $store,
        private Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): array
    {
        self::refuseUnknownPlatform($data->platform);

        $verdicts = [];
        foreach ($data->verdicts as $index => $raw) {
            try {
                $verdicts[] = new AccountVerdict(
                    publisherHandle: (string) ($raw['publisherHandle'] ?? ''),
                    username: self::nullableString($raw['username'] ?? null),
                    official: (bool) ($raw['official'] ?? false),
                    evidenceUrl: self::nullableString($raw['evidenceUrl'] ?? null),
                    reason: (string) ($raw['reason'] ?? ''),
                    judgedBy: $data->judgedBy,
                    lastPostedOn: self::nullableString($raw['lastPostedOn'] ?? null),
                    evidence: is_array($raw['evidence'] ?? null) ? $raw['evidence'] : null,
                );
            } catch (\InvalidArgumentException $invalid) {
                throw new BadRequestHttpException(
                    sprintf('verdict %d is not usable: %s', $index, $invalid->getMessage()),
                    $invalid,
                );
            }
        }

        $caller = $this->security->getUser();

        try {
            $recorded = $this->store->record(
                $data->platform,
                $verdicts,
                $caller instanceof Member ? $caller->getId() : null,
            );
        } catch (\InvalidArgumentException $invalid) {
            throw new BadRequestHttpException($invalid->getMessage(), $invalid);
        }

        return ['recorded' => $recorded];
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}

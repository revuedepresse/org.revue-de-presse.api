<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\Resource;

use App\NewsReview\Domain\Publisher\AccountVerdict;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One vetting run's conclusions, written in a single request so the stored
 * picture is never half a run.
 */
final class AccountVerdictBatch
{
    #[Assert\NotBlank]
    public string $judgedBy = '';

    public string $platform = AccountVerdict::DEFAULT_PLATFORM;

    /** @var array<int, array<string, mixed>> */
    #[Assert\Count(min: 1, max: 500)]
    public array $verdicts = [];
}

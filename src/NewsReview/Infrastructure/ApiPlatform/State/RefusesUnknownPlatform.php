<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\State;

use App\NewsReview\Domain\Publisher\AccountVerdict;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

trait RefusesUnknownPlatform
{
    private static function refuseUnknownPlatform(string $platform): void
    {
        if (!in_array($platform, AccountVerdict::PLATFORMS, true)) {
            throw new BadRequestHttpException(sprintf(
                'unknown platform "%s", expected one of: %s',
                $platform,
                implode(', ', AccountVerdict::PLATFORMS),
            ));
        }
    }
}

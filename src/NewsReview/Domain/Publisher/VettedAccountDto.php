<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Publisher;

/**
 * An account a caption may name, with the grounds for naming it.
 */
final readonly class VettedAccountDto
{
    public function __construct(
        public string $publisherHandle,
        public string $username,
        public string $evidenceUrl,
        public ?string $reason,
        public ?string $lastPostedOn,
        public ?string $confirmedOn,
    ) {
    }
}

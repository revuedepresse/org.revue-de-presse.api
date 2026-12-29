<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Publisher;

use InvalidArgumentException;

/**
 * What a vetting run concluded about one publisher.
 */
final readonly class AccountVerdict
{
    public const PLATFORMS = ['tiktok', 'threads'];

    /** What a caller that names no platform means. */
    public const DEFAULT_PLATFORM = 'tiktok';

    public function __construct(
        public string $publisherHandle,
        public ?string $username,
        public bool $official,
        public ?string $evidenceUrl,
        public string $reason,
        public string $judgedBy,
        public ?string $lastPostedOn,
        public ?array $evidence,
    ) {
        if ($this->publisherHandle === '') {
            throw new InvalidArgumentException('a verdict names the publisher it is about');
        }

        // The table refuses this too; refusing it here names the offending
        // publisher instead of surfacing a constraint violation.
        if ($this->official && ($this->username === null || $this->evidenceUrl === null)) {
            throw new InvalidArgumentException(sprintf(
                'an account called official must carry a username and the page that declared it (%s)',
                $this->publisherHandle,
            ));
        }
    }
}

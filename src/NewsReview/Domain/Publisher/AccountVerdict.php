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

    private const MAX_NAME_LENGTH = 255;
    private const MAX_URL_LENGTH = 2048;
    private const MAX_REASON_LENGTH = 2000;
    private const MAX_EVIDENCE_BYTES = 65536;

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

        $this->refuseUnless(mb_strlen($this->publisherHandle) <= self::MAX_NAME_LENGTH, 'a publisher handle is too long');
        $this->refuseUnless(mb_strlen($this->judgedBy) <= self::MAX_NAME_LENGTH, 'the name of the judge is too long');
        $this->refuseUnless(mb_strlen($this->reason) <= self::MAX_REASON_LENGTH, 'the reason is too long');
        $this->refuseUnless(
            $this->username === null || preg_match('/\A[A-Za-z0-9._]{1,64}\z/', $this->username) === 1,
            'a username holds letters, digits, dots and underscores',
        );
        $this->refuseUnless(
            $this->evidenceUrl === null || self::isWebAddress($this->evidenceUrl),
            'the evidence is an http(s) address',
        );
        $this->refuseUnless(
            $this->lastPostedOn === null || self::startsWithDate($this->lastPostedOn),
            'the last post is dated Y-m-d',
        );
        $this->refuseUnless(
            $this->evidence === null || strlen((string) json_encode($this->evidence)) <= self::MAX_EVIDENCE_BYTES,
            'the evidence is too large',
        );
    }

    private function refuseUnless(bool $holds, string $rule): void
    {
        if (!$holds) {
            throw new InvalidArgumentException(sprintf('%s (%s)', $rule, mb_substr($this->publisherHandle, 0, self::MAX_NAME_LENGTH)));
        }
    }

    private static function isWebAddress(string $address): bool
    {
        return strlen($address) <= self::MAX_URL_LENGTH
            && preg_match('#\Ahttps?://[^\s\x00-\x1F]+\z#i', $address) === 1
            && is_string(parse_url($address, PHP_URL_HOST));
    }

    private static function startsWithDate(string $date): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?:[T ][0-9:.Z+-]*)?\z/', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}

<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Http;

use Psr\Clock\ClockInterface;

/**
 * The site's word that a person has just signed in to Bluesky: an HMAC under a
 * key that only the site and this API hold.
 */
final class SiteProof
{
    private const LONGEST_SECONDS = 300;

    public function __construct(
        #[\SensitiveParameter] private readonly string $key,
        private readonly ClockInterface $clock,
    ) {
    }

    public function holds(string $did, string $handle, mixed $until, mixed $proof): bool
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->key === '' || !is_int($until) || !is_string($proof) || $until < $now || $until > $now + self::LONGEST_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', "studio session\n$did\n$handle\n$until", $this->key), $proof);
    }
}

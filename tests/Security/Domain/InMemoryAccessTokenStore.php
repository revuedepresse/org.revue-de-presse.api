<?php
declare(strict_types=1);

namespace App\Tests\Security\Domain;

use App\Security\Domain\AccessTokenRecord;
use App\Security\Domain\AccessTokenStore;
use App\Security\Domain\TokenGrant;

final class InMemoryAccessTokenStore implements AccessTokenStore
{
    /** @var array<string, AccessTokenRecord> */
    private array $records = [];

    public function put(string $tokenPlaintext, string $memberId, int $ttlSeconds, TokenGrant $grant): void
    {
        $key = hash('sha256', $tokenPlaintext);
        $now = new \DateTimeImmutable();
        $this->records[$key] = new AccessTokenRecord(
            $memberId,
            $now,
            $now->modify(sprintf('%+d seconds', $ttlSeconds)),
            $grant,
        );
    }

    public function resolve(string $tokenPlaintext): ?AccessTokenRecord
    {
        $key = hash('sha256', $tokenPlaintext);
        $record = $this->records[$key] ?? null;
        if ($record === null) {
            return null;
        }
        if ($record->isExpired()) {
            unset($this->records[$key]);

            return null;
        }

        return $record;
    }

    public function revoke(string $tokenPlaintext): void
    {
        unset($this->records[hash('sha256', $tokenPlaintext)]);
    }

    public function hasKey(string $key): bool
    {
        return isset($this->records[$key]);
    }
}

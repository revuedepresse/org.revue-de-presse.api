<?php
declare(strict_types=1);

namespace App\Security\Infrastructure\Redis;

use App\Security\Domain\AccessTokenRecord;
use App\Security\Domain\AccessTokenStore;
use App\Security\Domain\TokenGrant;

final class RedisAccessTokenStore implements AccessTokenStore
{
    private const KEY_PREFIX = 'auth:bearer:';

    public function __construct(private readonly object $redis)
    {
    }

    public function put(string $tokenPlaintext, string $memberId, int $ttlSeconds, TokenGrant $grant): void
    {
        $now = time();
        $payload = json_encode([
            'm' => $memberId,
            'i' => $now,
            'e' => $now + $ttlSeconds,
            'g' => $grant->value,
        ], JSON_THROW_ON_ERROR);

        $this->client()->setex(self::KEY_PREFIX . hash('sha256', $tokenPlaintext), $ttlSeconds, $payload);
    }

    public function resolve(string $tokenPlaintext): ?AccessTokenRecord
    {
        $raw = $this->client()->get(self::KEY_PREFIX . hash('sha256', $tokenPlaintext));
        if ($raw === null || $raw === false) {
            return null;
        }

        $data = json_decode((string) $raw, true);
        if (!is_array($data) || !isset($data['m'], $data['i'], $data['e'])) {
            return null;
        }

        $expiresAt = (new \DateTimeImmutable())->setTimestamp((int) $data['e']);
        if ($expiresAt <= new \DateTimeImmutable()) {
            return null;
        }

        return new AccessTokenRecord(
            (string) $data['m'],
            (new \DateTimeImmutable())->setTimestamp((int) $data['i']),
            $expiresAt,
            // A record that does not say how it was granted gets the lesser right.
            TokenGrant::tryFrom((string) ($data['g'] ?? '')) ?? TokenGrant::Device,
        );
    }

    public function revoke(string $tokenPlaintext): void
    {
        $this->client()->del(self::KEY_PREFIX . hash('sha256', $tokenPlaintext));
    }

    /**
     * The injected object is either a Predis client (direct) or a wrapper exposing
     * getClient(). Support both shapes so test doubles and prod wiring can share
     * this class.
     */
    private function client(): object
    {
        if (method_exists($this->redis, 'getClient')) {
            return $this->redis->getClient();
        }

        return $this->redis;
    }
}

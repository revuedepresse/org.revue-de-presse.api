<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Cache;

use App\Infrastructure\Cache\RedisCache;
use App\NewsReview\Domain\Cache\HighlightCacheStore;

final class RedisHighlightCacheStore implements HighlightCacheStore
{
    private const SCAN_COUNT = 500;

    public function __construct(
        private readonly ?RedisCache $redis,
    ) {
    }

    public function has(string $key): bool
    {
        return (int) $this->client()->exists($key) > 0;
    }

    public function read(string $key): ?string
    {
        $raw = $this->client()->get($key);

        return is_string($raw) ? $raw : null;
    }

    public function forget(string $key): bool
    {
        return (int) $this->client()->del([$key]) > 0;
    }

    /** @return array<int, string> */
    public function keysMatching(string $pattern): array
    {
        $client = $this->client();

        // SCAN rather than KEYS: this runs against the cache a visitor's
        // request is being served from, and KEYS holds the server for the
        // whole keyspace. A cursor may return the same key twice, hence the
        // keying by name.
        $found  = [];
        $cursor = '0';

        do {
            [$cursor, $batch] = $client->scan($cursor, ['MATCH' => $pattern, 'COUNT' => self::SCAN_COUNT]);

            foreach ((array) $batch as $key) {
                $found[(string) $key] = true;
            }
        } while ((string) $cursor !== '0');

        $keys = array_keys($found);
        sort($keys);

        return $keys;
    }

    private function client(): object
    {
        if ($this->redis === null) {
            throw new \RuntimeException('no Redis connection to read the highlights cache through');
        }

        return $this->redis->getClient();
    }
}

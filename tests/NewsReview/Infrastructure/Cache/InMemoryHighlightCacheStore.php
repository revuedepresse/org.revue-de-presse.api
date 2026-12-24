<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Cache;

use App\NewsReview\Domain\Cache\HighlightCacheStore;

final class InMemoryHighlightCacheStore implements HighlightCacheStore
{
    /** @param array<string, string> $entries */
    public function __construct(private array $entries = [])
    {
    }

    public function write(string $key, string $value): void
    {
        $this->entries[$key] = $value;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->entries);
    }

    public function read(string $key): ?string
    {
        return $this->entries[$key] ?? null;
    }

    public function forget(string $key): bool
    {
        if (!array_key_exists($key, $this->entries)) {
            return false;
        }

        unset($this->entries[$key]);

        return true;
    }

    /** @return array<int, string> */
    public function keysMatching(string $pattern): array
    {
        return array_values(array_filter(
            array_keys($this->entries),
            static fn(string $key): bool => fnmatch($pattern, $key),
        ));
    }

    /** @return array<int, string> */
    public function keys(): array
    {
        $keys = array_keys($this->entries);
        sort($keys);

        return $keys;
    }
}

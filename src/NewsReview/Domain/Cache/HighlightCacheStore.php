<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Cache;

/**
 * The read-through cache of the highlights endpoint, as something other than
 * the endpoint can address it.
 *
 * Keys are a sha1 over the whole query, so one cannot be read back into the
 * day it holds: anything that drops a day has to recompute the keys with the
 * same class the endpoint writes them with. That is the whole reason this
 * port exists — a maintenance tool that reimplements the key format drops
 * nothing the day the format changes, and says it dropped nothing, which is
 * indistinguishable from there being nothing to drop.
 */
interface HighlightCacheStore
{
    public function has(string $key): bool;

    public function read(string $key): ?string;

    /** @return bool whether the key was there to be forgotten */
    public function forget(string $key): bool;

    /** @return array<int, string> */
    public function keysMatching(string $pattern): array;
}

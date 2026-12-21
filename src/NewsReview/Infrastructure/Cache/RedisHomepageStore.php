<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Cache;

use App\Infrastructure\Cache\RedisCache;
use App\NewsReview\Domain\Homepage\HomepageSnapshot;
use App\NewsReview\Domain\Homepage\HomepageStore;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use Psr\Log\LoggerInterface;

final class RedisHomepageStore implements HomepageStore
{
    public function __construct(
        private readonly ?RedisCache $redis,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function keyFor(PublisherList $list, Ranking $ranking): string
    {
        return sprintf('highlights:homepage:v1:%s:%s', $list->value, $ranking->value);
    }

    public function read(PublisherList $list, Ranking $ranking): ?HomepageSnapshot
    {
        if ($this->redis === null) {
            return null;
        }

        try {
            $raw = $this->redis->getClient()->get(self::keyFor($list, $ranking));
        } catch (\Throwable $exception) {
            // A store that cannot be read holds nothing, as far as a caller is
            // concerned. Falling back to the query is what this endpoint exists
            // to prevent, so the failure is reported and the answer is empty.
            $this->logger->warning('homepage store unreadable', ['error' => $exception->getMessage()]);

            return null;
        }

        if ($raw === null || $raw === false) {
            return null;
        }

        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? HomepageSnapshot::fromArray($decoded) : null;
    }

    public function write(PublisherList $list, Ranking $ranking, HomepageSnapshot $snapshot): void
    {
        if ($this->redis === null) {
            throw new \RuntimeException('no Redis connection to warm the homepage with');
        }

        // Written without an expiry, unlike the read-through keys next to it. A
        // TTL on a strictly-served key turns into an empty homepage the moment
        // it lapses, and the warmer is what decides this value is stale: it
        // replaces the key wholesale after each collection sweep.
        $this->redis->getClient()->set(
            self::keyFor($list, $ranking),
            json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR),
        );
    }
}

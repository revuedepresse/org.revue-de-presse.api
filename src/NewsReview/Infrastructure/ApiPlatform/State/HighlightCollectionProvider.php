<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\NewsReview\Domain\Model\HighlightDto;
use App\NewsReview\Domain\Model\HighlightDtoHydrator;
use App\NewsReview\Domain\Publication\LinkCards;
use App\NewsReview\Domain\Snapshot\Filter\HighlightFilters;
use App\NewsReview\Domain\Snapshot\CurrentDayReader;
use App\NewsReview\Domain\Snapshot\Filter\HighlightNormalizer;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;
use App\NewsReview\Domain\Snapshot\SnapshotsUnavailable;
use App\NewsReview\Domain\Snapshot\UnknownPublisherList;
use App\NewsReview\Domain\Snapshot\UnknownRanking;
use App\NewsReview\Infrastructure\Repository\CacheKey\HighlightCacheKey;

use App\Infrastructure\Cache\RedisCache;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * @implements ProviderInterface<HighlightDto>
 */
final class HighlightCollectionProvider implements ProviderInterface
{
    private const SETTLED_TTL = 3600;
    private const LIVE_TTL = 60;
    private const EMPTY_TTL = 60;
    private const MAX_ITEMS_PER_PAGE = 100;
    private const MAX_TERM_LENGTH = 200;
    private const MAX_AGGREGATES = 50;

    public function __construct(
        private readonly SnapshotReader $reader,
        private readonly HighlightFilters $filters,
        private readonly HighlightNormalizer $normalizer,
        private readonly ?RedisCache $redis,
        private readonly RequestStack $requestStack,
        private readonly LoggerInterface $logger,
        private readonly string $apiEnv,
        private readonly CurrentDayReader $currentDay,
        private readonly LinkCards $cards,
        private readonly string $defaultRanking = 'first-sighting',
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): iterable
    {
        try {
            return $this->highlights();
        } catch (SnapshotsUnavailable $exception) {
            $this->logger->critical($exception->getMessage());

            throw new ServiceUnavailableHttpException(null, $exception->getMessage(), $exception);
        }
    }

    /** @return iterable<HighlightDto> */
    private function highlights(): iterable
    {
        $request = $this->requestStack->getCurrentRequest();
        $query = $request !== null ? $request->query->all() : [];
        $params = $this->parseQuery($query);

        $bypass = $request !== null && $request->headers->has('x-benchmark') && $this->apiEnv !== 'prod';

        if ($bypass || $this->redis === null || !$this->isCacheable($params)) {
            $this->setCacheLabel($this->redis === null && !$bypass ? 'unknown' : 'bypass');

            return $this->loadFresh($params);
        }

        $live = $this->isDayInProgress($params);
        // A running day and a settled one are never the same reading, so they
        // never share a key: the live one expires with the page's own pace.
        $key = $live ? HighlightCacheKey::live($params) : HighlightCacheKey::settled($params);

        try {
            $client = $this->redis->getClient();
            $cached = $client->get($key);
            if ($cached !== null && $cached !== false) {
                $this->setCacheLabel('hit');
                $decoded = json_decode((string) $cached, true);

                return $this->dtosFromRaw(is_array($decoded) ? $decoded : []);
            }
            $this->setCacheLabel('miss');
            $fresh = iterator_to_array($this->loadFresh($params));
            $rawForCache = array_map(static fn(HighlightDto $d): array => (array) $d, $fresh);
            $ttl = match (true) {
                $live         => self::LIVE_TTL,
                $fresh === [] => self::EMPTY_TTL,
                default       => self::SETTLED_TTL,
            };
            $client->setex($key, $ttl, json_encode($rawForCache, JSON_THROW_ON_ERROR));

            return $fresh;
        } catch (SnapshotsUnavailable $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->logger->warning('redis read-through unavailable', ['error' => $exception->getMessage()]);
            $this->setCacheLabel('error');

            return $this->loadFresh($params);
        }
    }

    /**
     * Only the readings of one whole day are kept: free text and ranges have
     * no bound, so a reading kept for each would let anyone fill the cache.
     */
    private function isCacheable(array $params): bool
    {
        return $params['term'] === ''
            && $params['selectedAggregates'] === []
            && $params['startDate'] instanceof \DateTimeInterface
            && $params['endDate'] instanceof \DateTimeInterface
            && $params['startDate']->format('Y-m-d') === $params['endDate']->format('Y-m-d');
    }

    /**
     * Whether the request asks for the day that is still running. Such a day
     * has no stored snapshot until it is over, and its counters move.
     */
    private function isDayInProgress(array $params): bool
    {
        if (!$params['startDate'] instanceof \DateTimeInterface
            || !$params['endDate'] instanceof \DateTimeInterface) {
            return false;
        }

        $today = (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Paris')))->format('Y-m-d');

        return $params['startDate']->format('Y-m-d') === $today
            && $params['endDate']->format('Y-m-d') === $today;
    }

    private function loadFresh(array $params): iterable
    {
        $date = $params['startDate'] instanceof \DateTimeInterface
            ? $params['startDate']->format('Y-m-d')
            : 'unknown';

        if ($this->isDayInProgress($params)) {
            $statuses = $this->currentDay->read($date, $params['list']);
            $filtered = $this->filters->apply($statuses, $params);

            return array_map(fn(array $raw): HighlightDto => $this->normalizer->toDto($raw), $this->withLinkCards($filtered));
        }

        $snapshot = $this->reader->read($date, $params['list'], $params['ranking']);
        if ($snapshot === [] && $params['rankingFallback'] instanceof Ranking) {
            $snapshot = $this->reader->read($date, $params['list'], $params['rankingFallback']);
        }
        $statuses = $snapshot['statuses'] ?? $snapshot;
        if (!is_array($statuses)) {
            return [];
        }
        $filtered = $this->filters->apply(array_values($statuses), $params);

        return array_map(fn(array $raw): HighlightDto => $this->normalizer->toDto($raw), $this->withLinkCards($filtered));
    }

    /**
     * Two posts in three name no address in their text: the article is
     * reachable only through the link card Bluesky shows under the body, and
     * neither a stored snapshot nor the running day's counters carry it. It is
     * read here, once per answer, from the record the collector kept.
     *
     * @param  array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function withLinkCards(array $rows): array
    {
        $ids = array_values(array_filter(array_map(
            static fn(array $row): string => (string) ($row['publication_id'] ?? ''),
            $rows,
        )));

        try {
            $cards = $this->cards->of($ids);
        } catch (\Throwable $exception) {
            // A day of posts still reads without its links.
            $this->logger->warning('link cards unavailable', ['error' => $exception->getMessage()]);

            return $rows;
        }

        return array_map(
            static function (array $row) use ($cards): array {
                $card = $cards[(string) ($row['publication_id'] ?? '')] ?? null;
                if ($card === null) {
                    return $row;
                }

                return $row + ['link_url' => $card->url, 'link_title' => $card->title];
            },
            $rows,
        );
    }

    /**
     * @param  array<int, array<string, mixed>> $rows
     * @return array<int, HighlightDto>
     */
    private function dtosFromRaw(array $rows): array
    {
        return HighlightDtoHydrator::fromRows($rows);
    }

    private function parseQuery(array $query): array
    {
        $parsed = ['startDate' => null, 'endDate' => null];
        foreach (['includeRetweets', 'excludeMedia', 'distinctSources'] as $flag) {
            $parsed[$flag] = !empty($query[$flag]);
        }

        $itemsPerPage = $query['itemsPerPage'] ?? null;
        $parsed['itemsPerPage'] = is_numeric($itemsPerPage)
            ? max(1, min(self::MAX_ITEMS_PER_PAGE, (int) $itemsPerPage))
            : 25;

        $term = $query['term'] ?? '';
        if (!is_string($term) || mb_strlen($term) > self::MAX_TERM_LENGTH) {
            throw new BadRequestHttpException(sprintf('term is text of at most %d characters', self::MAX_TERM_LENGTH));
        }
        $parsed['term'] = $term;

        $selected = $query['selectedAggregates'] ?? [];
        $parsed['selectedAggregates'] = is_array($selected)
            ? array_values(array_unique(array_filter($selected, static fn(mixed $name): bool => is_string($name) && $name !== '')))
            : [];
        if (count($parsed['selectedAggregates']) > self::MAX_AGGREGATES) {
            throw new BadRequestHttpException(sprintf('at most %d selectedAggregates are accepted', self::MAX_AGGREGATES));
        }

        foreach (['startDate', 'endDate'] as $field) {
            if (isset($query[$field]) && is_string($query[$field])) {
                try {
                    $parsed[$field] = (new \DateTime($query[$field], new \DateTimeZone('Europe/Paris')))->setTime(0, 1);
                } catch (\Throwable) {
                    $parsed[$field] = null;
                }
            }
        }

        try {
            $parsed['list'] = PublisherList::fromQuery($query['list'] ?? null);
        } catch (UnknownPublisherList $exception) {
            throw new BadRequestHttpException($exception->getMessage(), $exception);
        }

        try {
            $parsed['ranking'] = Ranking::fromQuery($query['ranking'] ?? null, Ranking::from($this->defaultRanking));
        } catch (UnknownRanking $exception) {
            throw new BadRequestHttpException($exception->getMessage(), $exception);
        }

        // A ranking nobody asked for by name may fall back to first-sighting,
        // the only ranking every day has: French media end-of-day snapshots
        // start on 2025-03-04, and older days would otherwise come back empty.
        $rankingAskedFor = isset($query['ranking']) && $query['ranking'] !== '';
        $parsed['rankingFallback'] = !$rankingAskedFor && $parsed['ranking'] !== Ranking::FirstSighting
            ? Ranking::FirstSighting
            : null;

        return $parsed;
    }

    private function setCacheLabel(string $label): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request !== null) {
            $request->attributes->set('_highlights_cache', $label);
        }
    }
}

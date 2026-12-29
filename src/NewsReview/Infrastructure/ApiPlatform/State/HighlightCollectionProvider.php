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
use App\NewsReview\Domain\Snapshot\UnknownPublisherList;
use App\NewsReview\Domain\Snapshot\UnknownRanking;
use App\NewsReview\Infrastructure\Repository\CacheKey\HighlightCacheKey;

use App\Infrastructure\Cache\RedisCache;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @implements ProviderInterface<HighlightDto>
 */
final class HighlightCollectionProvider implements ProviderInterface
{
    private const SETTLED_TTL = 3600;
    private const LIVE_TTL = 60;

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
        $request = $this->requestStack->getCurrentRequest();
        $query = $request !== null ? $request->query->all() : [];
        $params = $this->parseQuery($query);

        $bypass = $request !== null && $request->headers->has('x-benchmark') && $this->apiEnv !== 'prod';

        if ($bypass || $this->redis === null) {
            $this->setCacheLabel($bypass ? 'bypass' : 'unknown');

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
            $client->setex($key, $live ? self::LIVE_TTL : self::SETTLED_TTL, json_encode($rawForCache, JSON_THROW_ON_ERROR));

            return $fresh;
        } catch (\Throwable $exception) {
            $this->logger->warning('redis read-through unavailable', ['error' => $exception->getMessage()]);
            $this->setCacheLabel('error');

            return $this->loadFresh($params);
        }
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
        $parsed = $query;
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

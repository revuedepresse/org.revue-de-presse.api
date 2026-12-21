<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\NewsReview\Domain\Homepage\HomepageSnapshot;
use App\NewsReview\Domain\Homepage\HomepageStore;
use App\NewsReview\Domain\Model\HighlightDto;
use App\NewsReview\Domain\Model\HighlightDtoHydrator;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\UnknownPublisherList;
use App\NewsReview\Domain\Snapshot\UnknownRanking;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The homepage's own reading, served strictly from what has been precomputed.
 *
 * The highlights collection is read-through: a key that is absent costs the
 * visitor who found it the whole snapshot query. The homepage is the one
 * address where that trade is wrong — it is the most requested page, it asks
 * the same question every time, and the answer only changes when a collection
 * sweep ends. So this provider has no path to the database at all. A cold
 * store answers empty and says so in x-cache, and the warmer, not a visitor,
 * pays for the query.
 *
 * @implements ProviderInterface<HighlightDto>
 */
final class HomepageCollectionProvider implements ProviderInterface
{
    public function __construct(
        private readonly HomepageStore $store,
        private readonly RequestStack $requestStack,
        private readonly string $defaultRanking = 'first-sighting',
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): iterable
    {
        $request = $this->requestStack->getCurrentRequest();
        $query   = $request !== null ? $request->query->all() : [];

        try {
            $list = PublisherList::fromQuery($query['list'] ?? null);
        } catch (UnknownPublisherList $exception) {
            throw new BadRequestHttpException($exception->getMessage(), $exception);
        }

        try {
            $ranking = Ranking::fromQuery($query['ranking'] ?? null, Ranking::from($this->defaultRanking));
        } catch (UnknownRanking $exception) {
            throw new BadRequestHttpException($exception->getMessage(), $exception);
        }

        $snapshot = $this->store->read($list, $ranking);

        if (!$snapshot instanceof HomepageSnapshot) {
            $this->describe('cold', null);

            return [];
        }

        $this->describe('hit', $snapshot);

        return HighlightDtoHydrator::fromRows($snapshot->rows);
    }

    private function describe(string $label, ?HomepageSnapshot $snapshot): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return;
        }

        $request->attributes->set('_highlights_cache', $label);

        if ($snapshot instanceof HomepageSnapshot) {
            // Which day this payload describes, and when it was computed. The
            // homepage shows a day it did not name in the request, so it has to
            // be told, and a reader can see how stale the answer is.
            $request->attributes->set('_homepage_day', $snapshot->day);
            $request->attributes->set('_homepage_computed_at', $snapshot->computedAt->format(\DateTimeInterface::ATOM));
        }
    }
}

<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\ApiPlatform\State;

use ApiPlatform\Metadata\GetCollection;
use App\NewsReview\Domain\Model\HighlightDto;
use App\NewsReview\Domain\Snapshot\Filter\HighlightFilters;
use App\NewsReview\Domain\Snapshot\Filter\HighlightNormalizer;
use App\NewsReview\Domain\Snapshot\SnapshotReader;
use App\NewsReview\Infrastructure\ApiPlatform\State\HighlightCollectionProvider;
use App\NewsReview\Infrastructure\Repository\FilesystemSnapshotReader;
use App\Tests\Infrastructure\Cache\InMemoryRedisCache;
use App\NewsReview\Domain\Publication\LinkCard;
use App\Tests\NewsReview\Infrastructure\Publication\InMemoryLinkCards;
use App\Tests\NewsReview\Infrastructure\Repository\InMemoryCurrentDayReader;
use App\Tests\NewsReview\Infrastructure\Repository\InMemorySnapshotReader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class HighlightCollectionProviderTest extends TestCase
{
    public function test_returns_normalized_dtos_from_snapshot(): void
    {
        $reader = new InMemorySnapshotReader([
            '2026-05-01' => [
                'statuses' => [[
                    'screen_name'         => 'a',
                    'reposts'             => 1,
                    'likes'               => 2,
                    'text'                => 'hi',
                    'publication_id'      => 'at://did/x/p1',
                    'publicationDateTime' => '2026-05-01T10:00:00+02:00',
                ]],
            ],
        ]);
        $stack = new RequestStack();
        $stack->push(Request::create('/api/highlights?startDate=2026-05-01&endDate=2026-05-01&includeRetweets=0'));

        $provider = new HighlightCollectionProvider(
            $reader,
            new HighlightFilters(),
            new HighlightNormalizer(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
            currentDay: new InMemoryCurrentDayReader(),
            cards: new InMemoryLinkCards(),
        );

        $items = iterator_to_array($provider->provide(new GetCollection(uriTemplate: '/highlights')));

        self::assertCount(1, $items);
        self::assertInstanceOf(HighlightDto::class, $items[0]);
        self::assertSame('a', $items[0]->screenName);
    }

    public function test_a_blank_aggregate_is_no_selection_and_free_text_is_never_cached(): void
    {
        $row = static fn(string $text): array => ['screen_name' => $text, 'reposts' => 1, 'likes' => 2, 'text' => $text, 'publication_id' => 'at://did/x/' . $text, 'publicationDateTime' => '2026-04-02T10:00:00+02:00'];
        $ask = static function (string $query) use ($row): array {
            $request = Request::create('/api/highlights?startDate=2026-04-02&endDate=2026-04-02' . $query);
            $stack = new RequestStack();
            $stack->push($request);
            $provider = new HighlightCollectionProvider(
                new InMemorySnapshotReader(['2026-04-02' => [$row('one'), $row('two')]]),
                new HighlightFilters(),
                new HighlightNormalizer(),
                new \App\Tests\Infrastructure\Cache\InMemoryRedisCache(),
                $stack,
                new NullLogger(),
                apiEnv: 'prod',
                currentDay: new InMemoryCurrentDayReader(),
                cards: new InMemoryLinkCards(),
            );

            return [count([...$provider->provide(new GetCollection(uriTemplate: '/highlights'))]), $request->attributes->get('_highlights_cache')];
        };

        self::assertSame([2, 'miss'], $ask('&selectedAggregates[]='));
        self::assertSame([2, 'hit'], $ask(''));
        self::assertSame([2, 'hit'], $ask('&page=2&page=999&unknown=x'));
        self::assertSame([1, 'bypass'], $ask('&term=one'));
        self::assertSame([0, 'bypass'], $ask('&selectedAggregates[]=;list%3Dcoop-medias'));

        $this->expectException(BadRequestHttpException::class);
        $ask('&term=' . str_repeat('x', 201));
    }

    public function test_a_past_day_without_posts_is_kept_a_minute_and_one_with_posts_an_hour(): void
    {
        $ttlOf = static function (string $day, array $snapshots): int {
            InMemoryRedisCache::reset();
            $stack = new RequestStack();
            $stack->push(Request::create(sprintf('/api/highlights?startDate=%1$s&endDate=%1$s', $day)));
            $provider = self::providerReading(new InMemorySnapshotReader($snapshots), $stack);
            iterator_to_array($provider->provide(new GetCollection(uriTemplate: '/highlights')));

            $entries = InMemoryRedisCache::entries();
            self::assertCount(1, $entries);

            return array_values($entries)[0]['expires_at'] - time();
        };
        $row = ['screen_name' => 'a', 'reposts' => 1, 'likes' => 2, 'text' => 'hi', 'publication_id' => 'at://did/x/p1', 'publicationDateTime' => '2026-04-03T10:00:00+02:00'];

        self::assertEqualsWithDelta(60, $ttlOf('2026-04-03', []), 2);
        self::assertEqualsWithDelta(3600, $ttlOf('2026-04-03', ['2026-04-03' => [$row]]), 2);
    }

    public function test_days_that_cannot_be_read_are_an_error_and_never_kept(): void
    {
        InMemoryRedisCache::reset();
        $stack = new RequestStack();
        $stack->push(Request::create('/api/highlights?startDate=2026-04-04&endDate=2026-04-04'));
        $provider = self::providerReading(new FilesystemSnapshotReader('/nowhere', new NullLogger()), $stack);

        try {
            iterator_to_array($provider->provide(new GetCollection(uriTemplate: '/highlights')));
            self::fail('An unreadable store was answered as an empty day.');
        } catch (ServiceUnavailableHttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
        }

        self::assertSame([], InMemoryRedisCache::entries());
    }

    private static function providerReading(SnapshotReader $reader, RequestStack $stack): HighlightCollectionProvider
    {
        return new HighlightCollectionProvider(
            $reader,
            new HighlightFilters(),
            new HighlightNormalizer(),
            new InMemoryRedisCache(),
            $stack,
            new NullLogger(),
            apiEnv: 'prod',
            currentDay: new InMemoryCurrentDayReader(),
            cards: new InMemoryLinkCards(),
        );
    }

    public function test_empty_snapshot_returns_empty_collection(): void
    {
        $reader = new InMemorySnapshotReader();
        $stack  = new RequestStack();
        $stack->push(Request::create('/api/highlights?startDate=1999-01-01&endDate=1999-01-01&includeRetweets=0'));

        $provider = new HighlightCollectionProvider(
            $reader,
            new HighlightFilters(),
            new HighlightNormalizer(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
            currentDay: new InMemoryCurrentDayReader(),
            cards: new InMemoryLinkCards(),
        );

        $items = iterator_to_array($provider->provide(new GetCollection(uriTemplate: '/highlights')));

        self::assertSame([], $items);
    }

    public function test_list_parameter_selects_that_list_snapshot(): void
    {
        $row = static fn(string $screenName): array => [
            'screen_name'         => $screenName,
            'reposts'             => 1,
            'likes'               => 2,
            'text'                => 'hi',
            'publication_id'      => 'at://did/x/' . $screenName,
            'publicationDateTime' => '2026-05-01T10:00:00+02:00',
        ];
        $reader = new InMemorySnapshotReader(
            ['2026-05-01' => [$row('lemonde.fr')]],
            ['coop-medias' => ['2026-05-01' => [$row('reporterre.net')]]],
        );

        $screenNames = function (string $query) use ($reader): array {
            $stack = new RequestStack();
            $stack->push(Request::create('/api/highlights?startDate=2026-05-01&endDate=2026-05-01&includeRetweets=0' . $query));
            $provider = new HighlightCollectionProvider(
                $reader,
                new HighlightFilters(),
                new HighlightNormalizer(),
                null,
                $stack,
                new NullLogger(),
                apiEnv: 'test',
            currentDay: new InMemoryCurrentDayReader(),
            cards: new InMemoryLinkCards(),
            );

            return array_map(
                static fn(HighlightDto $dto): string => $dto->screenName,
                iterator_to_array($provider->provide(new GetCollection(uriTemplate: '/highlights'))),
            );
        };

        self::assertSame(['lemonde.fr'], $screenNames(''));
        self::assertSame(['lemonde.fr'], $screenNames('&list=fr'));
        self::assertSame(['reporterre.net'], $screenNames('&list=coop-medias'));
    }

    public function test_ranking_parameter_and_configured_default_select_the_snapshot(): void
    {
        $row = static fn(string $screenName): array => [
            'screen_name'         => $screenName,
            'reposts'             => 1,
            'likes'               => 2,
            'text'                => 'hi',
            'publication_id'      => 'at://did/x/' . $screenName,
            'publicationDateTime' => '2026-05-01T10:00:00+02:00',
        ];
        $reader = new InMemorySnapshotReader(
            ['2026-05-01' => [$row('first-sighting.fr')]],
            [],
            ['fr' => ['2026-05-01' => [$row('end-of-day.fr')]]],
        );

        $screenNames = function (string $query, string $defaultRanking) use ($reader): array {
            $stack = new RequestStack();
            $stack->push(Request::create('/api/highlights?startDate=2026-05-01&endDate=2026-05-01&includeRetweets=0' . $query));
            $provider = new HighlightCollectionProvider(
                $reader,
                new HighlightFilters(),
                new HighlightNormalizer(),
                null,
                $stack,
                new NullLogger(),
                apiEnv: 'test',
            currentDay: new InMemoryCurrentDayReader(),
            cards: new InMemoryLinkCards(),
                defaultRanking: $defaultRanking,
            );

            return array_map(
                static fn(HighlightDto $dto): string => $dto->screenName,
                iterator_to_array($provider->provide(new GetCollection(uriTemplate: '/highlights'))),
            );
        };

        self::assertSame(['first-sighting.fr'], $screenNames('', 'first-sighting'));
        self::assertSame(['end-of-day.fr'], $screenNames('', 'end-of-day'));
        self::assertSame(['end-of-day.fr'], $screenNames('&ranking=end-of-day', 'first-sighting'));
        self::assertSame(['first-sighting.fr'], $screenNames('&ranking=first-sighting', 'end-of-day'));
    }

    public function test_default_end_of_day_falls_back_to_first_sighting_where_a_day_has_none(): void
    {
        $row = static fn(string $screenName): array => [
            'screen_name'         => $screenName,
            'reposts'             => 1,
            'likes'               => 2,
            'text'                => 'hi',
            'publication_id'      => 'at://did/x/' . $screenName,
            'publicationDateTime' => '2018-01-01T10:00:00+01:00',
        ];
        // French media end-of-day snapshots only start on 2025-03-04: older
        // days have a first-sighting snapshot and nothing else.
        $reader = new InMemorySnapshotReader(['2018-01-01' => [$row('first-sighting.fr')]]);

        $screenNames = function (string $query) use ($reader): array {
            $stack = new RequestStack();
            $stack->push(Request::create('/api/highlights?startDate=2018-01-01&endDate=2018-01-01&includeRetweets=0' . $query));
            $provider = new HighlightCollectionProvider(
                $reader,
                new HighlightFilters(),
                new HighlightNormalizer(),
                null,
                $stack,
                new NullLogger(),
                apiEnv: 'test',
            currentDay: new InMemoryCurrentDayReader(),
            cards: new InMemoryLinkCards(),
                defaultRanking: 'end-of-day',
            );

            return array_map(
                static fn(HighlightDto $dto): string => $dto->screenName,
                iterator_to_array($provider->provide(new GetCollection(uriTemplate: '/highlights'))),
            );
        };

        self::assertSame(['first-sighting.fr'], $screenNames(''));
        // Asked for by name, a ranking is never swapped for another one.
        self::assertSame([], $screenNames('&ranking=end-of-day'));
    }

    public function test_unknown_ranking_is_a_bad_request(): void
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/api/highlights?startDate=2026-05-01&endDate=2026-05-01&ranking=best'));

        $provider = new HighlightCollectionProvider(
            new InMemorySnapshotReader(),
            new HighlightFilters(),
            new HighlightNormalizer(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
            currentDay: new InMemoryCurrentDayReader(),
            cards: new InMemoryLinkCards(),
        );

        $this->expectException(BadRequestHttpException::class);

        $provider->provide(new GetCollection(uriTemplate: '/highlights'));
    }

    public function test_unknown_list_is_a_bad_request(): void
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/api/highlights?startDate=2026-05-01&endDate=2026-05-01&list=../../etc'));

        $provider = new HighlightCollectionProvider(
            new InMemorySnapshotReader(),
            new HighlightFilters(),
            new HighlightNormalizer(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
            currentDay: new InMemoryCurrentDayReader(),
            cards: new InMemoryLinkCards(),
        );

        $this->expectException(BadRequestHttpException::class);

        $provider->provide(new GetCollection(uriTemplate: '/highlights'));
    }

    public function test_x_benchmark_bypasses_redis_in_non_prod(): void
    {
        $reader = new InMemorySnapshotReader([
            '2026-05-01' => ['statuses' => []],
        ]);
        $request = Request::create('/api/highlights?startDate=2026-05-01&endDate=2026-05-01&includeRetweets=0');
        $request->headers->set('x-benchmark', '1');
        $stack = new RequestStack();
        $stack->push($request);

        $provider = new HighlightCollectionProvider(
            $reader,
            new HighlightFilters(),
            new HighlightNormalizer(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
            currentDay: new InMemoryCurrentDayReader(),
            cards: new InMemoryLinkCards(),
        );

        $provider->provide(new GetCollection(uriTemplate: '/highlights'));

        self::assertSame('bypass', $request->attributes->get('_highlights_cache'));
    }

    public function test_a_post_whose_only_address_is_its_card_carries_that_card(): void
    {
        $reader = new InMemorySnapshotReader([
            '2026-12-28' => [[
                'screen_name'         => 'alternatives-economiques.fr',
                'reposts'             => 21,
                'likes'               => 28,
                'text'                => 'L’enseigne Grand Frais affiche une croissance inédite.',
                'publication_id'      => 'at://did:plc:alter/app.bsky.feed.post/abc',
                'publicationDateTime' => '2026-12-28T08:31:00+01:00',
            ]],
        ]);
        $stack = new RequestStack();
        $stack->push(Request::create('/api/highlights?startDate=2026-12-28&endDate=2026-12-28&includeRetweets=0'));

        $provider = new HighlightCollectionProvider(
            $reader,
            new HighlightFilters(),
            new HighlightNormalizer(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
            currentDay: new InMemoryCurrentDayReader(),
            cards: new InMemoryLinkCards([
                'at://did:plc:alter/app.bsky.feed.post/abc' => new LinkCard(
                    'https://www.altereco.media/izo',
                    'Magasins Grand Frais : les coûts cachés de la perfection en rayon',
                ),
            ]),
        );

        $items = iterator_to_array($provider->provide(new GetCollection(uriTemplate: '/highlights')));

        self::assertSame('https://www.altereco.media/izo', $items[0]->linkUrl);
        self::assertSame('Magasins Grand Frais : les coûts cachés de la perfection en rayon', $items[0]->linkTitle);
    }

    public function test_a_post_with_no_card_carries_none(): void
    {
        $reader = new InMemorySnapshotReader([
            '2026-12-28' => [[
                'screen_name'         => 'humanite.fr',
                'reposts'             => 1,
                'likes'               => 2,
                'text'                => 'Un titre',
                'publication_id'      => 'at://did/x/p1',
                'publicationDateTime' => '2026-12-28T08:31:00+01:00',
            ]],
        ]);
        $stack = new RequestStack();
        $stack->push(Request::create('/api/highlights?startDate=2026-12-28&endDate=2026-12-28&includeRetweets=0'));

        $provider = new HighlightCollectionProvider(
            $reader,
            new HighlightFilters(),
            new HighlightNormalizer(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
            currentDay: new InMemoryCurrentDayReader(),
            cards: new InMemoryLinkCards(),
        );

        $items = iterator_to_array($provider->provide(new GetCollection(uriTemplate: '/highlights')));

        self::assertNull($items[0]->linkUrl);
        self::assertNull($items[0]->linkTitle);
    }
}

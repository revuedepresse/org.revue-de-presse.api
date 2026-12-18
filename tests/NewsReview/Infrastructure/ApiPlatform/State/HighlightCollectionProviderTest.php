<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\ApiPlatform\State;

use ApiPlatform\Metadata\GetCollection;
use App\NewsReview\Domain\Model\HighlightDto;
use App\NewsReview\Domain\Snapshot\Filter\HighlightFilters;
use App\NewsReview\Domain\Snapshot\Filter\HighlightNormalizer;
use App\NewsReview\Domain\EndOfDay\PostLinks;
use App\NewsReview\Domain\Snapshot\HighlightLinkRepair;
use App\NewsReview\Domain\Snapshot\TruncatedLinkExpander;
use App\NewsReview\Infrastructure\ApiPlatform\State\HighlightCollectionProvider;
use App\Tests\NewsReview\Infrastructure\Repository\InMemorySnapshotReader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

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
            self::noRepair(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
        );

        $items = iterator_to_array($provider->provide(new GetCollection(uriTemplate: '/highlights')));

        self::assertCount(1, $items);
        self::assertInstanceOf(HighlightDto::class, $items[0]);
        self::assertSame('a', $items[0]->screenName);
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
            self::noRepair(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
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
            self::noRepair(),
                null,
                $stack,
                new NullLogger(),
                apiEnv: 'test',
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
            self::noRepair(),
                null,
                $stack,
                new NullLogger(),
                apiEnv: 'test',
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
            self::noRepair(),
                null,
                $stack,
                new NullLogger(),
                apiEnv: 'test',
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
            self::noRepair(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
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
            self::noRepair(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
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
            self::noRepair(),
            null,
            $stack,
            new NullLogger(),
            apiEnv: 'test',
        );

        $provider->provide(new GetCollection(uriTemplate: '/highlights'));

        self::assertSame('bypass', $request->attributes->get('_highlights_cache'));
    }

    private static function noRepair(): HighlightLinkRepair
    {
        $silent = new class implements PostLinks {
            public function linksByUri(array $uris): array
            {
                return [];
            }
        };

        return new HighlightLinkRepair($silent, new TruncatedLinkExpander(), new NullLogger());
    }
}

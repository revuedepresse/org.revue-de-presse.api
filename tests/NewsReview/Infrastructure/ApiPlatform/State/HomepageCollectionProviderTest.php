<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\ApiPlatform\State;

use ApiPlatform\Metadata\GetCollection;
use App\NewsReview\Domain\Homepage\HomepageSnapshot;
use App\NewsReview\Domain\Model\HighlightDto;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;
use App\NewsReview\Infrastructure\ApiPlatform\State\HomepageCollectionProvider;
use App\Tests\NewsReview\Infrastructure\Homepage\InMemoryHomepageStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class HomepageCollectionProviderTest extends TestCase
{
    public function test_serves_the_rows_that_were_stored(): void
    {
        $store = new InMemoryHomepageStore();
        $store->write(
            PublisherList::FrenchMedia,
            Ranking::FirstSighting,
            new HomepageSnapshot('2026-12-21', new \DateTimeImmutable('2026-12-21T19:00:00+01:00'), [[
                'publicationId' => 'at://did/x/p1',
                'screenName'    => 'a',
                'text'          => 'hi',
                'reposts'       => 3,
                'likes'         => 4,
                'replies'       => 1,
                'date'          => '2026-12-21T10:00:00+01:00',
                'url'           => 'https://bsky.app/profile/a/post/p1',
            ]]),
        );

        $stack = new RequestStack();
        $stack->push($request = Request::create('/api/homepage'));

        $items = iterator_to_array($this->providerFor($store, $stack)->provide(new GetCollection(uriTemplate: '/homepage')));

        self::assertCount(1, $items);
        self::assertInstanceOf(HighlightDto::class, $items[0]);
        self::assertSame('a', $items[0]->screenName);
        self::assertSame(3, $items[0]->reposts);
        self::assertSame('hit', $request->attributes->get('_highlights_cache'));
        self::assertSame('2026-12-21', $request->attributes->get('_homepage_day'));
    }

    public function test_a_cold_store_serves_nothing_rather_than_querying(): void
    {
        $stack = new RequestStack();
        $stack->push($request = Request::create('/api/homepage'));

        $items = iterator_to_array($this->providerFor(new InMemoryHomepageStore(), $stack)->provide(new GetCollection(uriTemplate: '/homepage')));

        self::assertSame([], $items);
        self::assertSame('cold', $request->attributes->get('_highlights_cache'));
        self::assertNull($request->attributes->get('_homepage_day'));
    }

    /**
     * The guarantee this endpoint rests on is structural, not a branch anyone
     * has to remember: a provider that is handed no reader cannot read.
     */
    public function test_cannot_reach_the_snapshot_reader_at_all(): void
    {
        $parameters = (new \ReflectionClass(HomepageCollectionProvider::class))->getConstructor()?->getParameters() ?? [];

        $types = array_map(
            static fn(\ReflectionParameter $p): string => (string) $p->getType(),
            $parameters,
        );

        foreach ($types as $type) {
            self::assertStringNotContainsString(SnapshotReader::class, $type);
        }
    }

    public function test_serves_each_list_and_ranking_its_own_rows(): void
    {
        $store = new InMemoryHomepageStore();
        $store->write(
            PublisherList::CoopMedias,
            Ranking::EndOfDay,
            new HomepageSnapshot('2026-12-21', new \DateTimeImmutable(), [[
                'publicationId' => 'at://did/x/p2',
                'screenName'    => 'coop',
                'date'          => '2026-12-21T10:00:00+01:00',
            ]]),
        );

        $stack = new RequestStack();
        $stack->push(Request::create('/api/homepage?list=coop-medias&ranking=end-of-day'));

        $items = iterator_to_array($this->providerFor($store, $stack)->provide(new GetCollection(uriTemplate: '/homepage')));

        self::assertCount(1, $items);
        self::assertSame('coop', $items[0]->screenName);

        // The same store, asked for a pairing nothing was written for.
        $other = new RequestStack();
        $other->push(Request::create('/api/homepage?list=coop-medias&ranking=first-sighting'));

        self::assertSame([], iterator_to_array($this->providerFor($store, $other)->provide(new GetCollection(uriTemplate: '/homepage'))));
    }

    public function test_rejects_a_list_nobody_publishes(): void
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/api/homepage?list=no-such-list'));

        $this->expectException(BadRequestHttpException::class);

        iterator_to_array($this->providerFor(new InMemoryHomepageStore(), $stack)->provide(new GetCollection(uriTemplate: '/homepage')));
    }

    private function providerFor(InMemoryHomepageStore $store, RequestStack $stack): HomepageCollectionProvider
    {
        return new HomepageCollectionProvider($store, $stack);
    }
}

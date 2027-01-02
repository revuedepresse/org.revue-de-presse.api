<?php
declare(strict_types=1);

namespace App\Tests\Studio\Infrastructure;

use App\Studio\Domain\StudioRefusal;
use App\Studio\Infrastructure\Bluesky\HttpPosts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpPostsTest extends TestCase
{
    public function test_it_goes_straight_to_the_period_and_stops_before_it(): void
    {
        $asked = [];
        $pages = [
            ['cursor' => '2026-01-02T00:00:00Z', 'feed' => [self::item('1', '2026-01-03T00:00:00Z'), ['reason' => [], ...self::item('2', '2026-01-03T00:00:00Z')]]],
            ['cursor' => '2025-12-30T00:00:00Z', 'feed' => [self::item('3', '2026-01-01T00:00:00Z'), self::item('4', '2025-12-31T00:00:00Z'), self::item('5', '2026-01-01T00:00:00Z', 'did:plc:other')]],
        ];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$asked, &$pages): MockResponse {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $asked[] = $query['cursor'];

            return new MockResponse((string) json_encode(array_shift($pages)));
        });

        $found = (new HttpPosts($http))->by('did:plc:me', new \DateTimeImmutable('2026-01-01 UTC'), new \DateTimeImmutable('2026-01-05 UTC'));

        self::assertSame(['1', '3'], array_map(static fn ($post): string => $post->uri, $found));
        self::assertSame(['2026-01-05T00:00:00.000Z', '2026-01-02T00:00:00Z'], $asked);
    }

    public function test_it_names_each_post_it_asks_for(): void
    {
        $url = '';
        $http = new MockHttpClient(static function (string $method, string $asked) use (&$url): MockResponse {
            $url = $asked;

            return new MockResponse((string) json_encode(['posts' => [self::item('at://a', '2026-01-01T00:00:00Z')['post']]]));
        });

        self::assertSame(['at://a'], array_keys((new HttpPosts($http))->named(['at://a', 'at://b'])));
        self::assertStringEndsWith('getPosts?uris=at%3A%2F%2Fa&uris=at%3A%2F%2Fb', $url);
    }

    public function test_a_silent_bluesky_is_a_passing_refusal(): void
    {
        try {
            (new HttpPosts(new MockHttpClient(new MockResponse('', ['http_code' => 500]))))->named(['at://a']);
            self::fail('nothing was refused');
        } catch (StudioRefusal $refusal) {
            self::assertSame('bluesky-unavailable', $refusal->reason);
            self::assertTrue($refusal->isPassing());
        }
    }

    private static function item(string $uri, string $at, string $did = 'did:plc:me'): array
    {
        return ['post' => ['uri' => $uri, 'cid' => 'c', 'author' => ['did' => $did, 'handle' => 'me.example'], 'record' => ['text' => 'x', 'createdAt' => $at]]];
    }
}

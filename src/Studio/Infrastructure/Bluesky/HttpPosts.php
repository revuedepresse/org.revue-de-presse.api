<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Bluesky;

use App\Studio\Domain\OwnPost;
use App\Studio\Domain\Posts;
use App\Studio\Domain\StudioRefusal;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class HttpPosts implements Posts
{
    private const API = 'https://public.api.bsky.app/xrpc/';
    private const MOST_PAGES = 20;

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public function by(string $did, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        // This feed's cursor is a moment, so any day is reached at once.
        $cursor = $to->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        $found = [];
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $read = $this->read('app.bsky.feed.getAuthorFeed', [
                'actor' => $did, 'limit' => 100, 'filter' => 'posts_with_replies', 'cursor' => $cursor,
            ]);
            $items = is_array($read['feed'] ?? null) ? $read['feed'] : [];
            foreach ($items as $item) {
                if (isset($item['reason']) || !is_array($item['post'] ?? null)) {
                    continue;
                }
                $post = OwnPost::fromView($item['post']);
                if ($post !== null && $post->did === $did && $post->at >= $from && $post->at < $to) {
                    $found[$post->uri] = $post;
                }
            }

            $next = $read['cursor'] ?? null;
            if ($items === [] || !is_string($next) || $next === $cursor || self::isBefore($next, $from)) {
                break;
            }
            $cursor = $next;
        }

        return array_values($found);
    }

    public function named(array $uris): array
    {
        if ($uris === []) {
            return [];
        }
        $read = $this->read('app.bsky.feed.getPosts', ['uris' => $uris]);
        $found = [];
        foreach (is_array($read['posts'] ?? null) ? $read['posts'] : [] as $view) {
            $post = is_array($view) ? OwnPost::fromView($view) : null;
            if ($post !== null) {
                $found[$post->uri] = $post;
            }
        }

        return $found;
    }

    private static function isBefore(string $cursor, \DateTimeImmutable $from): bool
    {
        try {
            return new \DateTimeImmutable($cursor) < $from;
        } catch (\Exception) {
            return false;
        }
    }

    /** @return array<mixed> */
    private function read(string $method, array $query): array
    {
        $spelled = (string) preg_replace('/%5B\d+%5D=/', '=', http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        try {
            return $this->http->request('GET', self::API . $method . '?' . $spelled, ['timeout' => 10, 'max_duration' => 20])->toArray();
        } catch (ExceptionInterface $exception) {
            throw new StudioRefusal('bluesky-unavailable', 502, $exception);
        }
    }
}

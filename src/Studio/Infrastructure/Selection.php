<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure;

use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\UnknownPublisherList;
use App\Studio\Domain\Matcher;
use App\Studio\Domain\OwnPost;
use App\Studio\Domain\Period;
use App\Studio\Domain\Posts;
use App\Studio\Domain\Story;
use App\Studio\Domain\StudioRefusal;
use App\Studio\Infrastructure\Ranking\RankedStories;
use Psr\Clock\ClockInterface;

/**
 * What an account may put in a video: its own posts about ranked stories.
 */
final class Selection
{
    public const FEWEST = 6;
    public const MOST = 10;

    public function __construct(
        private readonly Posts $posts,
        private readonly RankedStories $stories,
        private readonly ClockInterface $clock,
    ) {
    }

    public static function listNamed(mixed $list): PublisherList
    {
        try {
            return PublisherList::fromQuery($list);
        } catch (UnknownPublisherList $exception) {
            throw new StudioRefusal('bad-list', 400, $exception);
        }
    }

    /** @return array{stories: list<Story>, matched: list<array{post: OwnPost, story: Story}>} */
    public function offered(string $did, mixed $day, mixed $days, PublisherList $list): array
    {
        $period = Period::of($day, $days, $this->clock->now());
        $stories = $this->stories->of($period, $list);

        return [
            'stories' => $stories,
            'matched' => Matcher::match($did, $this->posts->by($did, $period->startsAt(), $period->endsAt()), $stories),
        ];
    }

    /** @return list<array<string, mixed>> the cards, in the order asked for */
    public function cards(string $did, mixed $day, mixed $days, PublisherList $list, mixed $uris, bool $withPictures): array
    {
        if (!is_array($uris) || $uris !== array_filter($uris, is_string(...))) {
            throw new StudioRefusal('bad-request');
        }
        $uris = array_values(array_unique($uris));
        if (count($uris) < self::FEWEST) {
            throw new StudioRefusal('too-few-posts');
        }
        if (count($uris) > self::MOST) {
            throw new StudioRefusal('too-many-posts');
        }

        $stories = $this->stories->of(Period::of($day, $days, $this->clock->now()), $list);
        $named = $this->posts->named($uris);
        $ordered = array_values(array_filter(array_map(static fn (string $uri): ?OwnPost => $named[$uri] ?? null, $uris)));
        $matched = Matcher::match($did, $ordered, $stories);
        if (count($matched) !== count($uris)) {
            throw new StudioRefusal('not-your-post', 403);
        }

        return array_map(static fn (array $pair): array => [
            'uri' => $pair['post']->uri,
            'cid' => $pair['post']->cid,
            'name' => $pair['post']->name,
            'handle' => $pair['post']->handle,
            'text' => $pair['post']->text,
            'outlet' => $pair['story']->outlet,
            'headline' => $pair['story']->headline,
            'pictures' => $withPictures ? $pair['post']->pictures : [],
        ], $matched);
    }

    /** @param list<array<string, mixed>> $cards */
    public function stillHolds(string $did, array $cards): bool
    {
        $named = $this->posts->named(array_map(strval(...), array_column($cards, 'uri')));
        foreach ($cards as $card) {
            $post = $named[$card['uri']] ?? null;
            if ($post === null || $post->did !== $did || $post->cid !== $card['cid'] || $post->isRefused) {
                return false;
            }
        }

        return true;
    }
}

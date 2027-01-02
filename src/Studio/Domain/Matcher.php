<?php
declare(strict_types=1);

namespace App\Studio\Domain;

final class Matcher
{
    /**
     * @param list<OwnPost> $posts
     * @param list<Story> $stories
     * @return list<array{post: OwnPost, story: Story}>
     */
    public static function match(string $did, array $posts, array $stories): array
    {
        $matched = [];
        foreach ($posts as $post) {
            if ($post->did !== $did || $post->isRefused || $post->text === '') {
                continue;
            }
            foreach ($stories as $story) {
                if (Period::counts($post->at, $story->day) && self::isAbout($post, $story)) {
                    $matched[] = ['post' => $post, 'story' => $story];
                    break;
                }
            }
        }

        return $matched;
    }

    private static function isAbout(OwnPost $post, Story $story): bool
    {
        if (in_array($story->uri, $post->refers, true)) {
            return true;
        }

        $told = array_filter([
            ArticleAddress::normalised($story->url()),
            $story->link === null ? null : ArticleAddress::normalised($story->link),
        ]);

        return array_intersect(array_map(ArticleAddress::normalised(...), $post->links), $told) !== [];
    }
}

<?php
declare(strict_types=1);

namespace App\Tests\Studio\Domain;

use App\Studio\Domain\ArticleAddress;
use App\Studio\Domain\Matcher;
use App\Studio\Domain\OwnPost;
use App\Studio\Domain\Period;
use App\Studio\Domain\Story;
use App\Studio\Domain\StudioRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MatcherTest extends TestCase
{
    private const ME = 'did:plc:me';
    private const STORY = 'at://did:plc:outlet/app.bsky.feed.post/abc';

    public static function about(): iterable
    {
        yield 'a quote' => [['embed' => ['record' => ['uri' => self::STORY]]]];
        yield 'a quote with pictures' => [['embed' => ['record' => ['record' => ['uri' => self::STORY]]]]];
        yield 'an answer' => [['reply' => ['parent' => ['uri' => self::STORY], 'root' => ['uri' => 'at://x']]]];
        yield 'an answer further down' => [['reply' => ['parent' => ['uri' => 'at://x'], 'root' => ['uri' => self::STORY]]]];
        yield 'the same article, shared by its card' => [['embed' => ['external' => ['uri' => 'http://outlet.fr/a?utm_source=bsky&id=3#top']]]];
        yield 'the same article, linked in the text' => [['facets' => [self::link('https://www.outlet.fr/a/?id=3', 0, 2)]]];
        yield 'the post itself, linked' => [['facets' => [self::link('https://bsky.app/profile/outlet.fr/post/abc', 0, 2)]]];
    }

    #[DataProvider('about')]
    public function test_it_finds_what_is_about_a_ranked_story(array $record): void
    {
        self::assertCount(1, Matcher::match(self::ME, [self::post($record)], [self::story()]));
    }

    public function test_it_leaves_out_what_is_not(): void
    {
        $quote = ['embed' => ['record' => ['uri' => self::STORY]]];
        $posts = [
            'about nothing ranked' => self::post([]),
            'another article of the outlet' => self::post(['embed' => ['external' => ['uri' => 'https://www.outlet.fr/a?id=4']]]),
            'somebody else' => self::post($quote, 'did:plc:other'),
            'before the day' => self::post([...$quote, 'createdAt' => '2026-12-30T22:59:59Z']),
            'more than seven days after' => self::post([...$quote, 'createdAt' => '2027-01-07T23:00:00Z']),
            'labelled by its author' => self::post([...$quote, 'labels' => ['values' => [['val' => 'graphic-media']]]]),
            'labelled by a moderator' => self::post($quote, view: ['labels' => [['val' => 'porn']]]),
            'without a word' => self::post([...$quote, 'text' => ' ']),
        ];
        foreach ($posts as $why => $post) {
            self::assertSame([], Matcher::match(self::ME, [$post], [self::story()]), $why);
        }
    }

    public function test_it_counts_a_post_to_the_last_minute_of_the_seventh_day(): void
    {
        $post = self::post(['embed' => ['record' => ['uri' => self::STORY]], 'createdAt' => '2027-01-07T22:59:59Z']);

        self::assertCount(1, Matcher::match(self::ME, [$post], [self::story()]));
    }

    public function test_it_takes_links_out_of_the_words_counting_in_bytes(): void
    {
        $text = 'Été à lire : outlet.fr/a… vraiment https://elsewhere.org/x';
        $start = (int) strpos($text, 'outlet');
        $post = self::post(['text' => $text, 'facets' => [self::link('https://outlet.fr/a', $start, $start + strlen('outlet.fr/a…'))]]);

        self::assertSame('Été à lire : vraiment', $post->text);
    }

    public function test_it_ignores_a_link_that_would_cut_a_letter_in_two(): void
    {
        self::assertSame('é', self::post(['text' => 'é', 'facets' => [self::link('https://a.fr', 1, 2)]])->text);
    }

    public function test_it_keeps_only_pictures_from_the_picture_host(): void
    {
        $post = self::post([], view: ['embed' => ['images' => [
            ['fullsize' => 'https://cdn.bsky.app/img/a', 'alt' => 'A'],
            ['fullsize' => 'https://elsewhere.org/img/a', 'alt' => 'B'],
        ]]]);

        self::assertSame([['url' => 'https://cdn.bsky.app/img/a', 'alt' => 'A']], $post->pictures);
    }

    public function test_it_never_takes_the_picture_of_a_link_or_of_a_quoted_post(): void
    {
        $post = self::post([], view: ['embed' => [
            'external' => ['thumb' => 'https://cdn.bsky.app/img/t'],
            'record' => ['embeds' => [['images' => [['fullsize' => 'https://cdn.bsky.app/img/q']]]]],
        ]]);

        self::assertSame([], $post->pictures);
    }

    public function test_what_is_not_a_web_address_has_no_article(): void
    {
        self::assertNull(ArticleAddress::normalised('javascript:alert(1)'));
        self::assertNull(ArticleAddress::normalised('http://'));
    }

    public static function refusedDays(): iterable
    {
        yield 'before the first ranking' => ['2025-03-03', 1];
        yield 'tomorrow' => ['2027-01-03', 1];
        yield 'no such day' => ['2026-02-30', 1];
        yield 'not a day' => [['2026-01-01'], 1];
        yield 'eight days' => ['2026-12-31', 8];
        yield 'no day at all' => ['2026-12-31', 0];
    }

    #[DataProvider('refusedDays')]
    public function test_it_refuses_days_out_of_reach(mixed $day, int $days): void
    {
        $this->expectExceptionObject(new StudioRefusal('bad-day'));

        Period::of($day, $days, new \DateTimeImmutable('2027-01-02 10:00 UTC'));
    }

    public function test_today_is_the_day_in_paris(): void
    {
        $justAfterMidnightInParis = new \DateTimeImmutable('2027-01-02 23:30 UTC');

        self::assertSame(['2027-01-03'], Period::of('2027-01-03', null, $justAfterMidnightInParis)->days);
    }

    public function test_earlier_days_stop_at_the_first_ranking(): void
    {
        self::assertSame(['2025-03-05', '2025-03-04'], Period::of('2025-03-05', '7', new \DateTimeImmutable('2027-01-02 UTC'))->days);
    }

    public static function addresses(): iterable
    {
        yield 'a handle and a bare address' => ['Bravo @ami.bsky.social, voir lemonde.fr/article !', 'Bravo @ami, voir !'];
        yield 'an address alone' => ['Lu sur www.mediapart.fr ce matin', 'Lu sur ce matin'];
        yield 'words that only look like one' => ['C’est fini.Une page… 1.5 et/ou 2.0, J.-C. et U.S.A.', 'C’est fini.Une page… 1.5 et/ou 2.0, J.-C. et U.S.A.'];
    }

    #[DataProvider('addresses')]
    public function test_no_address_is_left_on_a_card(string $written, string $shown): void
    {
        self::assertSame($shown, self::post(['text' => $written])->text);
    }

    public function test_a_name_that_is_an_address_gives_way_to_the_handle(): void
    {
        $named = static fn (string $name): string => self::post([], view: ['author' => ['did' => self::ME, 'handle' => 'me.example', 'displayName' => $name]])->name;

        self::assertSame(['Camille', 'me.example'], [$named('Camille camille.fr'), $named('camille.fr')]);
    }

    private static function link(string $uri, int $start, int $end): array
    {
        return ['index' => ['byteStart' => $start, 'byteEnd' => $end], 'features' => [['uri' => $uri]]];
    }

    private static function story(): Story
    {
        return new Story(self::STORY, 'outlet.fr', '2026-12-31', 'https://www.outlet.fr/a?id=3', null);
    }

    private static function post(array $record, string $did = self::ME, array $view = []): OwnPost
    {
        $post = OwnPost::fromView([
            'uri' => 'at://mine', 'cid' => 'c', 'author' => ['did' => $did, 'handle' => 'me.example'],
            'record' => ['text' => 'My own words', 'createdAt' => '2026-12-31T12:00:00Z', ...$record],
            ...$view,
        ]);
        self::assertNotNull($post);

        return $post;
    }
}

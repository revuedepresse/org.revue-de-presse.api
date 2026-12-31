<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Highlights;

use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Infrastructure\Highlights\SnapshotHighlightsFetcher;
use App\NewsReview\Domain\Publication\LinkCard;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;
use App\Tests\NewsReview\Infrastructure\Publication\InMemoryLinkCards;
use PHPUnit\Framework\TestCase;

final class SnapshotHighlightsFetcherTest extends TestCase
{
    public function test_truncates_to_10_and_maps_fields(): void
    {
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array {
                $rows = [];
                for ($i = 1; $i <= 12; $i++) {
                    $rows[] = ['screen_name' => "pub{$i}", 'text' => "text {$i}", 'reposts' => $i, 'likes' => $i * 2, 'url' => "https://x/{$i}"];
                }
                return $rows;
            }
        };
        $fetcher = new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards());
        $views = $fetcher->fetchTop10(new \DateTimeImmutable('2026-05-23'));
        self::assertCount(10, $views);
        self::assertSame('01', $views[0]->rank);
        self::assertSame('pub1', $views[0]->screen_name);
    }

    public function test_a_post_s_pictures_reach_the_view(): void
    {
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, ?Ranking $ranking = null): array {
                return [[
                    'screen_name' => 'pub', 'text' => 'texte', 'reposts' => 1, 'likes' => 2,
                    'publication_id' => 'at://did:plc:x/app.bsky.feed.post/1',
                    'illustrations' => [[
                        'thumb' => 'https://pictures.example/thumb.jpeg',
                        'full' => 'https://pictures.example/full.jpeg',
                        'alt' => 'une photographie',
                        'kind' => 'picture',
                        'width' => 1000,
                        'height' => 666,
                    ]],
                ]];
            }
        };

        $views = (new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards()))
            ->fetchTop10(new \DateTimeImmutable('2026-05-23'));

        self::assertCount(1, $views[0]->illustrations);
        self::assertSame('https://pictures.example/thumb.jpeg', $views[0]->illustrations[0]['thumb']);
        self::assertSame('une photographie', $views[0]->illustrations[0]['alt']);
    }

    public function test_direction_overrides_are_removed_from_the_letter(): void
    {
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, ?Ranking $ranking = null): array {
                return [['screen_name' => 'pub', 'text' => "a\u{202E}b\u{2066}c", 'reposts' => 1, 'likes' => 2]];
            }
        };

        $views = (new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards()))
            ->fetchTop10(new \DateTimeImmutable('2026-05-23'));

        self::assertSame('abc', $views[0]->text);
    }

    public function test_a_post_without_pictures_carries_none(): void
    {
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, ?Ranking $ranking = null): array {
                return [['screen_name' => 'pub', 'text' => 'texte', 'reposts' => 1, 'likes' => 2]];
            }
        };

        $views = (new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards()))
            ->fetchTop10(new \DateTimeImmutable('2026-05-23'));

        self::assertSame([], $views[0]->illustrations);
    }

    public function test_the_us_edition_reads_the_us_list_and_dates_it_in_english(): void
    {
        $asked = [];
        $reader = new class($asked) implements SnapshotReader {
            /** @param array<int, PublisherList> $asked */
            public function __construct(private array &$asked) {}

            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array {
                $this->asked[] = $list;

                return [[
                    'screen_name' => 'nytimes.com',
                    'text' => 'A headline',
                    'publicationDateTime' => '2026-12-26T14:05:00+00:00',
                    'reposts' => 7, 'likes' => 9, 'url' => 'https://x/1',
                ]];
            }
        };

        $views = (new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards()))
            ->fetchTop10(new \DateTimeImmutable('2026-12-26'), Edition::UsMedia);

        self::assertSame(
            ['us'],
            array_unique(array_map(static fn (PublisherList $list): string => $list->value, $asked)),
        );
        self::assertCount(1, $views);
        // December, not décembre.
        self::assertStringContainsString('December', $views[0]->date);
        self::assertStringNotContainsString('décembre', $views[0]->date);
    }

    public function test_a_french_edition_still_reads_its_own_list_in_french(): void
    {
        $asked = [];
        $reader = new class($asked) implements SnapshotReader {
            /** @param array<int, PublisherList> $asked */
            public function __construct(private array &$asked) {}

            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array {
                $this->asked[] = $list;

                return [[
                    'screen_name' => 'lemonde.fr',
                    'text' => 'Un titre',
                    'publicationDateTime' => '2026-12-26T14:05:00+00:00',
                    'reposts' => 7, 'likes' => 9, 'url' => 'https://x/1',
                ]];
            }
        };

        $views = (new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards()))
            ->fetchTop10(new \DateTimeImmutable('2026-12-26'), Edition::CoopMedias);

        self::assertSame(
            ['coop-medias'],
            array_unique(array_map(static fn (PublisherList $list): string => $list->value, $asked)),
        );
        self::assertStringContainsString('décembre', $views[0]->date);
    }

    public function test_runs_text_through_the_canonical_cleaner(): void
    {
        // Smoke test that the fetcher delegates text normalisation to
        // TextCleaner. The cleaner's full behaviour is pinned by
        // TextCleanerTest; here we just confirm the wiring is live by
        // asserting that escape junk is gone.
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array {
                return [[
                    'screen_name' => 'humanite.fr',
                    'text' => '1er\xa0\mai et \n new lines',
                    'reposts' => 1, 'likes' => 1, 'url' => 'https://x/1',
                ]];
            }
        };
        $fetcher = new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards());
        $views = $fetcher->fetchTop10(new \DateTimeImmutable('2026-04-30'));

        self::assertSame("1er mai et \n new lines", $views[0]->text);
        self::assertStringNotContainsString('\\xa0', $views[0]->text);
        self::assertStringNotContainsString('\\n', $views[0]->text);
    }

    public function test_each_edition_reads_its_list_end_of_day_snapshot_and_falls_back_to_first_sighting(): void
    {
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array {
                // French media end-of-day snapshots start on 2025-03-04.
                if ($list === PublisherList::FrenchMedia && $ranking === Ranking::EndOfDay && $date < '2025-03-04') {
                    return [];
                }

                return [['screen_name' => $list->value . '.' . $ranking->value, 'text' => 't', 'reposts' => 1, 'likes' => 1, 'url' => 'https://x/1']];
            }
        };
        $fetcher = new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards());
        $screenName = static fn(string $date, Edition $edition): string => $fetcher->fetchTop10(new \DateTimeImmutable($date), $edition)[0]->screen_name;

        self::assertSame('fr.end-of-day', $screenName('2026-05-23', Edition::FrenchMedia));
        self::assertSame('coop-medias.end-of-day', $screenName('2026-05-23', Edition::CoopMedias));
        self::assertSame('fr-coop-medias.end-of-day', $screenName('2026-05-23', Edition::FrenchAndCoopMedias));
        self::assertSame('fr.first-sighting', $screenName('2018-01-01', Edition::FrenchMedia));
    }

    public function test_the_date_links_to_the_post_it_describes(): void
    {
        // Real snapshot rows carry no 'url' at all: they carry the at:// URI
        // the network addresses a post by. Without deriving the link from it
        // the newsletter renders <a href="">, which reads as a link and goes
        // nowhere.
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array {
                return [[
                    'screen_name'    => 'humanite.fr',
                    'publication_id' => 'at://did:plc:vaats7pht5zoubxm6zaxq2zd/app.bsky.feed.post/3mrf7xzy3u72s',
                    'text'           => 'Une publication',
                    'date'           => '2026-07-24T11:15:00',
                    'reposts'        => 3, 'likes' => 4,
                ]];
            }
        };

        $views = (new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards()))->fetchTop10(new \DateTimeImmutable('2026-07-24'));

        self::assertSame(
            'https://bsky.app/profile/humanite.fr/post/3mrf7xzy3u72s',
            $views[0]->url,
        );
    }

    public function test_an_explicit_url_is_preferred_over_a_derived_one(): void
    {
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array {
                return [[
                    'screen_name'    => 'afp.com',
                    'publication_id' => 'at://did:plc:x/app.bsky.feed.post/abc',
                    'url'            => 'https://bsky.app/profile/afp.com/post/explicit',
                    'text'           => '.', 'reposts' => 1, 'likes' => 1,
                ]];
            }
        };

        $views = (new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards()))->fetchTop10(new \DateTimeImmutable('2026-07-24'));

        self::assertSame('https://bsky.app/profile/afp.com/post/explicit', $views[0]->url);
    }

    public function test_each_post_shows_its_own_publication_time(): void
    {
        // Every card used to repeat the issue's date, so ten posts published
        // across a day all claimed the same moment.
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array {
                return [
                    ['screen_name' => 'humanite.fr', 'text' => '.', 'date' => '2026-07-24T11:15:00', 'reposts' => 1, 'likes' => 1],
                    ['screen_name' => 'afp.com',     'text' => '.', 'date' => '2026-07-24T15:23:18', 'reposts' => 1, 'likes' => 1],
                ];
            }
        };

        $views = (new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards()))->fetchTop10(new \DateTimeImmutable('2026-07-24'));

        self::assertNotSame($views[0]->date, $views[1]->date);
        self::assertStringContainsString('11:15', $views[0]->date);
        self::assertStringContainsString('15:23', $views[1]->date);
    }

    public function test_a_row_without_a_usable_link_renders_no_anchor(): void
    {
        // Better a plain date than an anchor that goes nowhere.
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array {
                return [['screen_name' => 'humanite.fr', 'text' => '.', 'reposts' => 1, 'likes' => 1]];
            }
        };

        $views = (new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards()))->fetchTop10(new \DateTimeImmutable('2026-07-24'));

        self::assertSame('', $views[0]->url);
    }

    public function test_it_carries_the_article_a_post_only_links_through_its_card(): void
    {
        // The post's own text names no address: without the card the reader
        // is left with a paragraph and nowhere to read the article.
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array {
                return [[
                    'screen_name' => 'alternatives-economiques.fr',
                    'text' => 'L’enseigne Grand Frais affiche une croissance inédite.',
                    'publication_id' => 'at://did:plc:alter/app.bsky.feed.post/abc',
                    'reposts' => 21, 'likes' => 28,
                ]];
            }
        };
        $cards = new InMemoryLinkCards([
            'at://did:plc:alter/app.bsky.feed.post/abc' => new LinkCard(
                'https://www.altereco.media/izo',
                'Magasins Grand Frais\\xa0\\: les coûts cachés de la perfection en rayon',
            ),
        ]);

        $views = (new SnapshotHighlightsFetcher($reader, $cards))->fetchTop10(new \DateTimeImmutable('2026-12-28'));

        self::assertSame('https://www.altereco.media/izo', $views[0]->link_url);
        // Cleaned like the body is: the stored escapes never reach an inbox.
        self::assertSame(
            'Magasins Grand Frais : les coûts cachés de la perfection en rayon',
            $views[0]->link_title,
        );
    }

    public function test_a_post_with_no_card_carries_no_article_link(): void
    {
        $reader = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array {
                return [['screen_name' => 'humanite.fr', 'text' => '.', 'publication_id' => 'at://x/1', 'reposts' => 1, 'likes' => 1]];
            }
        };

        $views = (new SnapshotHighlightsFetcher($reader, new InMemoryLinkCards()))->fetchTop10(new \DateTimeImmutable('2026-07-24'));

        self::assertNull($views[0]->link_url);
        self::assertNull($views[0]->link_title);
    }
}

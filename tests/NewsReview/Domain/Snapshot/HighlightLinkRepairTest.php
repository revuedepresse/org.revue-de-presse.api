<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Domain\Snapshot;

use App\NewsReview\Domain\EndOfDay\PostLinks;
use App\NewsReview\Domain\Model\HighlightDto;
use App\NewsReview\Domain\Snapshot\HighlightLinkRepair;
use App\NewsReview\Domain\Snapshot\TruncatedLinkExpander;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class HighlightLinkRepairTest extends TestCase
{
    /** @var list<list<string>> */
    private array $asked = [];

    private function repair(array $links, ?\Throwable $failure = null): HighlightLinkRepair
    {
        $source = new class($links, $failure, $this->asked) implements PostLinks {
            public function __construct(
                private readonly array $links,
                private readonly ?\Throwable $failure,
                public array &$asked,
            ) {
            }

            public function linksByUri(array $uris): array
            {
                $this->asked[] = $uris;
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return $this->links;
            }
        };

        return new HighlightLinkRepair($source, new TruncatedLinkExpander(), new NullLogger());
    }

    private static function highlight(string $id, string $text): HighlightDto
    {
        return new HighlightDto(
            publicationId: $id,
            screenName: 'streetpress.bsky.social',
            avatarUrl: null,
            text: $text,
            reposts: 16,
            likes: 22,
            replies: 0,
            date: new \DateTimeImmutable('2026-12-17 18:21:00'),
            url: 'https://bsky.app/profile/streetpress.bsky.social/post/abc',
        );
    }

    public function test_it_puts_the_whole_address_back_into_the_text(): void
    {
        $repair = $this->repair(['at://p/1' => ['https://www.youtube.com/watch?v=X0HYRAfeD6o&t=1234s']]);

        $repaired = $repair->repair([self::highlight('at://p/1', 'dix ans : www.youtube.com/watch?v=X0HY...')]);

        self::assertSame('dix ans : https://www.youtube.com/watch?v=X0HYRAfeD6o&t=1234s', $repaired[0]->text);
    }

    public function test_it_keeps_everything_else_about_the_post(): void
    {
        $repair = $this->repair(['at://p/1' => ['https://bonpote.com/le-climat/']]);

        $repaired = $repair->repair([self::highlight('at://p/1', 'bonpote.com/le-cl...')]);

        self::assertSame('streetpress.bsky.social', $repaired[0]->screenName);
        self::assertSame(16, $repaired[0]->reposts);
        self::assertSame(22, $repaired[0]->likes);
    }

    public function test_it_asks_about_nothing_when_no_address_was_cut(): void
    {
        $repair = $this->repair([]);

        $repaired = $repair->repair([self::highlight('at://p/1', 'lire sur reporterre.net/Le-glyphosate')]);

        self::assertSame([], $this->asked);
        self::assertSame('lire sur reporterre.net/Le-glyphosate', $repaired[0]->text);
    }

    public function test_it_asks_only_about_the_posts_whose_address_was_cut(): void
    {
        $repair = $this->repair(['at://p/2' => ['https://bonpote.com/le-climat/']]);

        $repair->repair([
            self::highlight('at://p/1', 'rien de coupé ici'),
            self::highlight('at://p/2', 'bonpote.com/le-cl...'),
        ]);

        self::assertSame([['at://p/2']], $this->asked);
    }

    public function test_it_serves_the_post_as_it_stands_when_bluesky_cannot_be_reached(): void
    {
        $repair = $this->repair([], new \RuntimeException('bluesky unreachable'));

        $repaired = $repair->repair([self::highlight('at://p/1', 'dix ans : www.youtube.com/watch?v=X0HY...')]);

        self::assertSame('dix ans : www.youtube.com/watch?v=X0HY...', $repaired[0]->text);
    }
}

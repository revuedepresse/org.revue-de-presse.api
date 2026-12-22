<?php
declare(strict_types=1);

namespace App\Tests\Threads\Infrastructure\Media;

use App\Threads\Infrastructure\Media\FilesystemMediaOffers;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FilesystemMediaOffersTest extends TestCase
{
    private string $dir;
    private string $source;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/threads-media-' . bin2hex(random_bytes(6));
        $this->source = tempnam(sys_get_temp_dir(), 'clip');
        file_put_contents($this->source, 'not really a video');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        @unlink($this->source);
    }

    #[Test]
    public function it_offers_a_file_under_a_token_that_cannot_be_guessed(): void
    {
        $offers = new FilesystemMediaOffers($this->dir);

        $first = $offers->offer($this->source, 'video/mp4', 3600, 'daily');
        $second = $offers->offer($this->source, 'video/mp4', 3600, null);

        self::assertNotSame($first->token, $second->token);
        self::assertGreaterThanOrEqual(32, strlen($first->token));
        self::assertTrue(FilesystemMediaOffers::isWellFormed($first->token));
        self::assertSame(filesize($this->source), $first->sizeInBytes);
        self::assertFileExists($offers->payloadPath($first->token));
    }

    #[Test]
    public function it_keeps_the_offer_readable_back(): void
    {
        $offers = new FilesystemMediaOffers($this->dir);
        $made = $offers->offer($this->source, 'video/mp4', 3600, 'daily');

        $read = $offers->find($made->token);

        self::assertNotNull($read);
        self::assertSame($made->token, $read->token);
        self::assertSame('video/mp4', $read->contentType);
        self::assertSame('daily', $read->note);
    }

    #[Test]
    public function it_does_not_resolve_a_token_it_never_issued(): void
    {
        $offers = new FilesystemMediaOffers($this->dir);

        self::assertNull($offers->find(str_repeat('a', 40)));
    }

    /**
     * The token reaches the filesystem, so anything that is not a token is
     * refused before it gets near a path.
     */
    #[Test]
    public function it_refuses_a_token_that_tries_to_leave_the_directory(): void
    {
        $offers = new FilesystemMediaOffers($this->dir);

        self::assertFalse(FilesystemMediaOffers::isWellFormed('../../etc/passwd'));
        self::assertNull($offers->find('../../etc/passwd'));

        $this->expectException(\InvalidArgumentException::class);
        $offers->payloadPath('../../etc/passwd');
    }

    #[Test]
    public function it_reports_an_offer_whose_moment_has_passed(): void
    {
        $offers = new FilesystemMediaOffers($this->dir);
        $offer = $offers->offer($this->source, 'video/mp4', 60, null);

        self::assertFalse($offer->hasExpired(new \DateTimeImmutable('now')));
        self::assertTrue($offer->hasExpired(new \DateTimeImmutable('+2 minutes')));
    }

    #[Test]
    public function it_prunes_what_has_expired_and_keeps_what_has_not(): void
    {
        $offers = new FilesystemMediaOffers($this->dir);
        $kept = $offers->offer($this->source, 'video/mp4', 3600, null);
        $stale = $offers->offer($this->source, 'video/mp4', 60, null);

        $removed = $offers->prune(new \DateTimeImmutable('+2 minutes'));

        self::assertCount(1, $removed);
        self::assertSame($stale->token, $removed[0]->token);
        self::assertNull($offers->find($stale->token));
        self::assertNotNull($offers->find($kept->token));
        self::assertFileDoesNotExist($offers->payloadPath($stale->token));
    }

    /**
     * A misconfigured app should not start. The alternative is a directory of
     * "" that only fails on the first fetch, long after the deploy looked fine.
     */
    #[Test]
    public function it_refuses_to_exist_without_a_directory(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/THREADS_MEDIA_DIR/');

        new FilesystemMediaOffers('');
    }

    #[Test]
    public function it_refuses_to_offer_a_file_that_is_not_there(): void
    {
        $offers = new FilesystemMediaOffers($this->dir);

        $this->expectException(\RuntimeException::class);
        $offers->offer($this->dir . '/absent.mp4', 'video/mp4', 3600, null);
    }
}

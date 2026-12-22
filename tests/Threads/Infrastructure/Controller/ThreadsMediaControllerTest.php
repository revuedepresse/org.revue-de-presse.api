<?php
declare(strict_types=1);

namespace App\Tests\Threads\Infrastructure\Controller;

use App\Threads\Infrastructure\Controller\ThreadsMediaController;
use App\Threads\Infrastructure\Media\FilesystemMediaOffers;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ThreadsMediaControllerTest extends TestCase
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
    public function it_serves_the_file_to_whoever_holds_the_token(): void
    {
        $offers = new FilesystemMediaOffers($this->dir);
        $offer = $offers->offer($this->source, 'video/mp4', 3600, null);

        $response = (new ThreadsMediaController($offers))($offer->token, Request::create('/'));

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('video/mp4', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
    }

    #[Test]
    public function it_answers_404_for_a_token_it_never_issued(): void
    {
        $response = (new ThreadsMediaController(new FilesystemMediaOffers($this->dir)))(
            str_repeat('b', 40),
            Request::create('/'),
        );

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    /**
     * 404 rather than 410: a distinct status would confirm that the token had
     * once been real, which is the one thing a guesser could learn here.
     */
    #[Test]
    public function it_answers_404_once_the_offer_has_expired_and_withdraws_it(): void
    {
        $offers = new FilesystemMediaOffers($this->dir);
        $offer = $offers->offer($this->source, 'video/mp4', 60, null);
        $past = $offers->payloadPath($offer->token);

        // Rewrite the manifest so the offer is already behind us.
        $manifest = substr($past, 0, -4) . '.json';
        $raw = json_decode((string) file_get_contents($manifest), true);
        $raw['expires_at'] = (new \DateTimeImmutable('-1 minute'))->format(\DateTimeInterface::ATOM);
        file_put_contents($manifest, json_encode($raw, JSON_THROW_ON_ERROR));

        $response = (new ThreadsMediaController($offers))($offer->token, Request::create('/'));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertFileDoesNotExist($past);
    }
}

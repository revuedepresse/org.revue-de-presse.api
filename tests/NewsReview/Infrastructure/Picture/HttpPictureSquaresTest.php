<?php

declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Picture;

use App\NewsReview\Domain\Picture\PictureUnreadable;
use App\NewsReview\Domain\Picture\SketchArtist;
use App\NewsReview\Infrastructure\Picture\HttpPictureSquares;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[RequiresPhpExtension('gd')]
final class HttpPictureSquaresTest extends TestCase
{
    private const ADDRESS = 'https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:a/one';

    public function test_a_picture_is_read_as_a_square_of_its_pixels(): void
    {
        $pixels = (new HttpPictureSquares(new MockHttpClient(new MockResponse(self::png(90, 30)))))->read(self::ADDRESS);

        self::assertCount(SketchArtist::SIDE ** 2, $pixels);
        self::assertSame([255.0, 0.0, 0.0], $pixels[0]);
    }

    public function test_a_still_is_followed_to_the_host_that_keeps_it(): void
    {
        $asked = [];
        $client = new MockHttpClient(static function (string $method, string $address) use (&$asked): MockResponse {
            $asked[] = $address;

            return count($asked) === 1
                ? new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://video.cdn.bsky.app/one.jpg']])
                : new MockResponse(self::png(9, 16));
        });

        self::assertNotEmpty((new HttpPictureSquares($client))->read('https://video.bsky.app/watch/one.jpg'));
        self::assertSame(['https://video.bsky.app/watch/one.jpg', 'https://video.cdn.bsky.app/one.jpg'], $asked);
    }

    #[DataProvider('foreignAddresses')]
    public function test_no_other_host_is_ever_asked(string $address): void
    {
        $client = new MockHttpClient(static fn(): never => self::fail('asked'));

        $this->expectException(PictureUnreadable::class);

        (new HttpPictureSquares($client))->read($address);
    }

    /** @return iterable<string, array{string}> */
    public static function foreignAddresses(): iterable
    {
        yield 'another host' => ['https://example.org/one.jpeg'];
        yield 'a host that only starts the same' => ['https://cdn.bsky.app.example.org/one'];
        yield 'in the clear' => ['http://cdn.bsky.app/one'];
        yield 'another port' => ['https://cdn.bsky.app:8443/one'];
        yield 'a file' => ['file:///etc/passwd'];
    }

    #[DataProvider('answersThatAreNoPicture')]
    public function test_an_answer_that_is_no_picture_is_refused(MockResponse $answer): void
    {
        $this->expectException(PictureUnreadable::class);

        // One answer alone: being asked a second time would be another failure.
        (new HttpPictureSquares(new MockHttpClient([$answer])))->read(self::ADDRESS);
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function answersThatAreNoPicture(): iterable
    {
        yield 'a page' => [new MockResponse('<html></html>')];
        yield 'gone' => [new MockResponse('', ['http_code' => 404])];
        yield 'elsewhere' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://example.org/']])];
        // A header that announces 60,000 pixels a side, and nothing behind it.
        yield 'too large to unpack' => [new MockResponse("\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 60000, 60000) . "\x08\x02\0\0\0\0\0\0\0")];
    }

    private static function png(int $width, int $height): string
    {
        $picture = imagecreatetruecolor($width, $height);
        imagefill($picture, 0, 0, 0xFF0000);
        ob_start();
        imagepng($picture);

        return (string) ob_get_clean();
    }
}

<?php

declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Picture;

use App\NewsReview\Domain\Picture\PictureSquares;
use App\NewsReview\Domain\Picture\PictureUnreadable;
use App\NewsReview\Domain\Picture\SketchArtist;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Reads a picture from the hosts Bluesky serves them from, and no other. */
final readonly class HttpPictureSquares implements PictureSquares
{
    private const array HOSTS = ['cdn.bsky.app', 'video.bsky.app', 'video.cdn.bsky.app'];
    private const array TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
    private const int MOST_BYTES = 5_000_000;
    private const int MOST_PIXELS = 12_000_000;
    private const string USER_AGENT = 'revue-de-presse.org picture sketches (+https://revue-de-presse.org)';

    public function __construct(private HttpClientInterface $httpClient)
    {
    }

    public function read(string $address): array
    {
        $response = $this->answerOf($address);

        // A video's still is kept on another host, which the first points to.
        if ($this->statusOf($response) === 302) {
            $response = $this->answerOf((string) $response->getInfo('redirect_url'));
        }

        return $this->squareOf($this->bytesOf($response));
    }

    private function answerOf(string $address): ResponseInterface
    {
        $parts = parse_url($address);

        if (!is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https'
            || !in_array($parts['host'] ?? '', self::HOSTS, true)
            || isset($parts['port']) || isset($parts['user'])) {
            throw new PictureUnreadable('not the address of a picture');
        }

        return $this->httpClient->request('GET', $address, [
            'headers' => ['User-Agent' => self::USER_AGENT],
            'max_redirects' => 0,
            'timeout' => 10,
            'max_duration' => 20,
            'on_progress' => static function (int $read): void {
                if ($read > self::MOST_BYTES) {
                    throw new PictureUnreadable('more than a picture');
                }
            },
        ]);
    }

    private function statusOf(ResponseInterface $response): int
    {
        try {
            return $response->getStatusCode();
        } catch (ExceptionInterface $failed) {
            throw new PictureUnreadable('could not be fetched', previous: $failed);
        }
    }

    private function bytesOf(ResponseInterface $response): string
    {
        $status = $this->statusOf($response);

        if ($status !== 200) {
            throw new PictureUnreadable(sprintf('answered %d', $status));
        }

        try {
            return $response->getContent(false);
        } catch (ExceptionInterface $failed) {
            throw new PictureUnreadable('could not be fetched', previous: $failed);
        }
    }

    /** @return list<array{float, float, float}> */
    private function squareOf(string $bytes): array
    {
        // Read from the header, before anything is unpacked.
        $header = @getimagesizefromstring($bytes);

        if ($header === false || !in_array($header[2], self::TYPES, true)) {
            throw new PictureUnreadable('not a picture');
        }

        if ($header[0] * $header[1] > self::MOST_PIXELS) {
            throw new PictureUnreadable('too large to unpack');
        }

        $picture = @imagecreatefromstring($bytes);

        if ($picture === false) {
            throw new PictureUnreadable('could not be unpacked');
        }

        $side = SketchArtist::SIDE;
        $square = imagecreatetruecolor($side, $side);
        // What shows through a transparent picture is the card, which is white.
        imagefill($square, 0, 0, 0xFFFFFF);
        imagecopyresampled($square, $picture, 0, 0, 0, 0, $side, $side, imagesx($picture), imagesy($picture));
        $pixels = [];

        for ($y = 0; $y < $side; $y++) {
            for ($x = 0; $x < $side; $x++) {
                $colour = (int) imagecolorat($square, $x, $y);
                $pixels[] = [(float) ($colour >> 16 & 255), (float) ($colour >> 8 & 255), (float) ($colour & 255)];
            }
        }

        return $pixels;
    }
}

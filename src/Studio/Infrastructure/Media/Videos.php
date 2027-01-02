<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Media;

use App\Studio\Domain\StudioRefusal;

/**
 * The videos, one file each under an unguessable name.
 *
 * The directory has to outlive a release, as a video is still being fetched
 * or waiting for its hour when the next one is installed.
 */
final class Videos
{
    private const MOST_BYTES = 200 * 1024 * 1024;
    private const SPARE_BYTES = 5 * 1024 * 1024 * 1024;

    public function __construct(private readonly string $directory, private readonly string $publicBaseUrl)
    {
    }

    /** Whether the disk, which other things share, can take another video. */
    public function hasRoom(): bool
    {
        $free = is_dir($this->directory) ? @disk_free_space($this->directory) : false;

        return $free === false || $free > self::SPARE_BYTES;
    }

    /** @param resource $stream */
    public function keep($stream, ?int $bytes = null): string
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o750, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('the directory of the studio videos cannot be made');
        }
        $token = bin2hex(random_bytes(24));
        $partial = $this->path($token) . '.partial';
        $file = fopen($partial, 'wb');
        if ($file === false) {
            throw new \RuntimeException('a studio video cannot be written');
        }
        $size = stream_copy_to_stream($stream, $file, self::MOST_BYTES + 1);
        $isWhole = fclose($file) && ($bytes === null || $size === $bytes);

        $head = (string) file_get_contents($partial, false, null, 4, 4);
        if ($size === false || $size > self::MOST_BYTES || !$isWhole || $head !== 'ftyp') {
            @unlink($partial);
            throw new StudioRefusal('bad-video');
        }
        if (!rename($partial, $this->path($token))) {
            throw new \RuntimeException('a studio video cannot be kept');
        }

        return $token;
    }

    public function path(string $token): string
    {
        if (preg_match('/\A[0-9a-f]{48}\z/', $token) !== 1) {
            throw new StudioRefusal('not-found', 404);
        }

        return $this->directory . '/' . $token . '.mp4';
    }

    public function url(string $token): string
    {
        return rtrim($this->publicBaseUrl, '/') . '/api/studio/media/' . $token . '.mp4';
    }

    /** Whether nothing is left of it. */
    public function drop(string $token): bool
    {
        return @unlink($this->path($token)) || !file_exists($this->path($token));
    }
}

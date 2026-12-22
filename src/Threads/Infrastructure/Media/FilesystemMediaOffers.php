<?php
declare(strict_types=1);

namespace App\Threads\Infrastructure\Media;

use App\Threads\Domain\Media\MediaOffer;

/**
 * Offers kept as a file and a JSON sidecar in one directory.
 *
 * The directory must outlive a release: a path inside one is rotated away
 * under the running process, and the offer would stop resolving mid-fetch.
 */
final class FilesystemMediaOffers
{
    /** Long enough that guessing is hopeless, short enough to paste. */
    private const TOKEN_BYTES = 24;

    private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{32,64}$/';

    public function __construct(private readonly string $directory)
    {
        if (trim($directory) === '') {
            throw new \LogicException(
                'THREADS_MEDIA_DIR is unset. It must name a writable directory that outlives a release.',
            );
        }
    }

    public static function isWellFormed(string $token): bool
    {
        return preg_match(self::TOKEN_PATTERN, $token) === 1;
    }

    public function offer(string $sourcePath, string $contentType, int $ttlSeconds, ?string $note): MediaOffer
    {
        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new \RuntimeException(sprintf('no readable file at "%s"', $sourcePath));
        }

        $this->ensureDirectory();

        $token = rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
        $size = filesize($sourcePath);
        if ($size === false) {
            throw new \RuntimeException(sprintf('cannot size "%s"', $sourcePath));
        }

        $offer = new MediaOffer(
            $token,
            $contentType,
            $size,
            (new \DateTimeImmutable('now'))->modify(sprintf('+%d seconds', $ttlSeconds)),
            $note,
        );

        if (!copy($sourcePath, $this->payloadPath($token))) {
            throw new \RuntimeException('could not place the file');
        }
        chmod($this->payloadPath($token), 0o640);

        $written = file_put_contents(
            $this->manifestPath($token),
            json_encode($offer->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
        );
        if ($written === false) {
            @unlink($this->payloadPath($token));
            throw new \RuntimeException('could not record the offer');
        }
        chmod($this->manifestPath($token), 0o640);

        return $offer;
    }

    public function find(string $token): ?MediaOffer
    {
        if (!self::isWellFormed($token)) {
            return null;
        }

        $manifest = $this->manifestPath($token);
        if (!is_file($manifest)) {
            return null;
        }

        $raw = file_get_contents($manifest);
        if ($raw === false) {
            return null;
        }

        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);

            return MediaOffer::fromArray($decoded);
        } catch (\Throwable) {
            return null;
        }
    }

    public function payloadPath(string $token): string
    {
        if (!self::isWellFormed($token)) {
            throw new \InvalidArgumentException('malformed token');
        }

        return $this->directory . '/' . $token . '.bin';
    }

    public function withdraw(string $token): void
    {
        if (!self::isWellFormed($token)) {
            return;
        }

        @unlink($this->payloadPath($token));
        @unlink($this->manifestPath($token));
    }

    /** @return list<MediaOffer> the offers removed */
    public function prune(\DateTimeImmutable $now): array
    {
        $removed = [];
        foreach (glob($this->directory . '/*.json') ?: [] as $manifest) {
            $token = basename($manifest, '.json');
            $offer = $this->find($token);
            if ($offer === null || $offer->hasExpired($now)) {
                $this->withdraw($token);
                if ($offer !== null) {
                    $removed[] = $offer;
                }
            }
        }

        return $removed;
    }

    private function manifestPath(string $token): string
    {
        if (!self::isWellFormed($token)) {
            throw new \InvalidArgumentException('malformed token');
        }

        return $this->directory . '/' . $token . '.json';
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (!mkdir($this->directory, 0o750, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(sprintf('cannot create "%s"', $this->directory));
        }
    }
}

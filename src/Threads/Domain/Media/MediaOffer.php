<?php
declare(strict_types=1);

namespace App\Threads\Domain\Media;

/**
 * A file offered for download under an unguessable name, until it expires.
 *
 * The token is the only credential: whoever holds it may fetch the file, and
 * nobody else can find it. That is the contract Meta's fetcher needs, since
 * it arrives unauthenticated and from an address nobody can predict.
 */
final readonly class MediaOffer
{
    public function __construct(
        public string $token,
        public string $contentType,
        public int $sizeInBytes,
        public \DateTimeImmutable $expiresAt,
        public ?string $note = null,
    ) {
    }

    public function hasExpired(\DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }

    /** @return array<string, string|int|null> */
    public function toArray(): array
    {
        return [
            'token'        => $this->token,
            'content_type' => $this->contentType,
            'size'         => $this->sizeInBytes,
            'expires_at'   => $this->expiresAt->format(\DateTimeInterface::ATOM),
            'note'         => $this->note,
        ];
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        foreach (['token', 'content_type', 'size', 'expires_at'] as $required) {
            if (!array_key_exists($required, $raw)) {
                throw new \InvalidArgumentException(sprintf('offer is missing "%s"', $required));
            }
        }

        return new self(
            (string) $raw['token'],
            (string) $raw['content_type'],
            (int) $raw['size'],
            new \DateTimeImmutable((string) $raw['expires_at']),
            isset($raw['note']) ? (string) $raw['note'] : null,
        );
    }
}

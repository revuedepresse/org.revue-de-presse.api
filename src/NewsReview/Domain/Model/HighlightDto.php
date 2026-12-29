<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Model;

use ApiPlatform\Metadata\ApiProperty;

final readonly class HighlightDto
{
    public function __construct(
        #[ApiProperty(identifier: true)]
        public string $publicationId,
        public string $screenName,
        public ?string $avatarUrl,
        public string $text,
        public int $reposts,
        public int $likes,
        public int $replies,
        public \DateTimeImmutable $date,
        public string $url,
        /** Where the post's link card points, when it carries one. */
        public ?string $linkUrl = null,
        /** The headline that card shows, as the publisher wrote it. */
        public ?string $linkTitle = null,
    ) {
    }
}

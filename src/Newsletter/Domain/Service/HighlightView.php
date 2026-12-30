<?php
declare(strict_types=1);

namespace App\Newsletter\Domain\Service;

final class HighlightView
{
    public function __construct(
        public readonly string $rank,
        public readonly string $screen_name,
        public readonly ?string $avatar_url,
        public readonly string $text,
        public readonly string $date,
        public readonly int $reposts,
        public readonly int $likes,
        public readonly string $url,
        public readonly ?string $link_url = null,
        public readonly ?string $link_title = null,
        public readonly ?string $link_host = null,
        /**
         * The pictures the post showed, as the snapshot states them: each a
         * map of thumb, full, alt and kind, with width and height where the
         * post declared them.
         *
         * @var list<array<string, mixed>>
         */
        public readonly array $illustrations = [],
    ) {}
}

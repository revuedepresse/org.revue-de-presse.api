<?php
declare(strict_types=1);

namespace App\Studio\Domain;

final readonly class Story
{
    public function __construct(
        public string $uri,
        public string $outlet,
        public string $day,
        public ?string $link,
        public ?string $headline,
    ) {
    }

    public function url(): string
    {
        $segments = explode('/', $this->uri);

        return sprintf('https://bsky.app/profile/%s/post/%s', $this->outlet, end($segments));
    }
}

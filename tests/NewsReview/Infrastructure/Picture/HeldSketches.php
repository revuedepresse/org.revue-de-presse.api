<?php

declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Picture;

use App\NewsReview\Domain\Picture\PictureSketch;
use App\NewsReview\Domain\Picture\PictureSketches;

final class HeldSketches implements PictureSketches
{
    /** @param array<string, string> $codes */
    public function __construct(public array $codes = [])
    {
    }

    public function of(array $addresses): array
    {
        return array_intersect_key($this->codes, array_flip($addresses));
    }

    public function keep(string $address, PictureSketch $sketch): void
    {
        $this->codes[$address] = $sketch->code;
    }
}

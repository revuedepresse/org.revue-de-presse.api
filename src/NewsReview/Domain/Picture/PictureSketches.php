<?php

declare(strict_types=1);

namespace App\NewsReview\Domain\Picture;

interface PictureSketches
{
    /**
     * @param list<string> $addresses
     *
     * @return array<string, string> the code of each sketch held, by the address of its picture
     */
    public function of(array $addresses): array;

    public function keep(string $address, PictureSketch $sketch): void;
}

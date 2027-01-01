<?php

declare(strict_types=1);

namespace App\NewsReview\Domain\Picture;

interface PictureSquares
{
    /**
     * @return list<array{float, float, float}> SketchArtist::SIDE rows of as many pixels
     *
     * @throws PictureUnreadable
     */
    public function read(string $address): array;
}

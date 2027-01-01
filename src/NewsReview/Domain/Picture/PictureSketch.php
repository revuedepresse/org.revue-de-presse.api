<?php

declare(strict_types=1);

namespace App\NewsReview\Domain\Picture;

/**
 * A picture told in a few soft ellipses, as a short code whoever shows it
 * can draw: a version, the colour of the ground, then eight characters an
 * ellipse, the lowest first. Those are its centre (x, y), its two radii and
 * its angle in base 36, and its colour as three hexadecimal digits.
 *
 * Positions and radii are thirty-fifths of the picture's own width and
 * height; an angle is a number of thirty-sixths of a half turn.
 */
final readonly class PictureSketch
{
    public const int STEPS = 35;
    public const int ANGLES = 36;
    public const float OPACITY = 0.6;

    private const string CODE = '/\A1[0-9a-f]{3}(?:[0-9a-z]{5}[0-9a-f]{3}){0,32}\z/';

    private function __construct(public string $code)
    {
    }

    /**
     * @param array{int, int, int}                                       $ground colours from 0 to 15
     * @param list<array{array{int, int, int, int, int}, array{int, int, int}}> $ellipses
     */
    public static function of(array $ground, array $ellipses): self
    {
        $code = '1' . self::colour($ground);

        foreach ($ellipses as [$shape, $colour]) {
            foreach ($shape as $value) {
                $code .= base_convert((string) $value, 10, 36);
            }

            $code .= self::colour($colour);
        }

        return self::fromCode($code);
    }

    public static function fromCode(string $code): self
    {
        if (preg_match(self::CODE, $code) !== 1) {
            throw new \InvalidArgumentException('not the code of a sketch');
        }

        return new self($code);
    }

    /** @param array{int, int, int} $colour */
    private static function colour(array $colour): string
    {
        return implode('', array_map(dechex(...), $colour));
    }
}

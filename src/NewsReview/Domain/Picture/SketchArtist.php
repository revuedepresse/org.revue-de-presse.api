<?php

declare(strict_types=1);

namespace App\NewsReview\Domain\Picture;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Finds the ellipses that come closest to a picture.
 *
 * They are laid one at a time, each where the sketch is furthest from the
 * picture, tried in many places and then nudged. Once all are laid, their
 * colours are settled together, since each one shows through the next.
 *
 * @phpstan-type Shape array{int, int, int, int, int}
 * @phpstan-type Colour array{float, float, float}
 * @phpstan-type Pixels list<Colour>
 */
final class SketchArtist
{
    public const int SIDE = 48;

    private const int PIXELS = self::SIDE * self::SIDE;
    // Squared distance an ellipse must take away to be worth its characters:
    // less than one step of one colour, over the whole picture.
    private const float WORTH_LAYING = self::PIXELS / 2;
    private const int TRIED = 120;
    private const int NUDGED = 200;
    private const float SHOWN = PictureSketch::OPACITY;
    private const float HIDDEN = 1 - PictureSketch::OPACITY;

    public function __construct(private readonly int $ellipses = 20)
    {
    }

    /**
     * @param list<array{float, float, float}> $picture a square of SIDE by SIDE pixels, row after row, from 0 to 255
     */
    public function sketch(array $picture): PictureSketch
    {
        if (count($picture) !== self::PIXELS) {
            throw new \InvalidArgumentException('a picture is sketched from a square of its pixels');
        }

        // The same picture always gives the same sketch.
        $chance = new Randomizer(new Mt19937(1));
        $ground = $this->average($picture);
        $drawn = array_fill(0, self::PIXELS, $ground);
        $shapes = [];

        for ($laid = 0; $laid < $this->ellipses; $laid++) {
            $shape = $this->nextShape($picture, $drawn, $chance);

            if ($shape === null) {
                break;
            }

            [$place, $colour] = $shape;
            $shapes[] = $place;

            foreach ($this->spans($place) as [$from, $to]) {
                for ($at = $from; $at < $to; $at++) {
                    foreach ([0, 1, 2] as $channel) {
                        $drawn[$at][$channel] = self::HIDDEN * $drawn[$at][$channel] + self::SHOWN * $colour[$channel];
                    }
                }
            }
        }

        $colours = $this->settleColours($picture, $shapes, $ground);
        $ground = array_shift($colours);

        return PictureSketch::of($ground, array_map(null, $shapes, $colours));
    }

    /**
     * @param Pixels $picture
     *
     * @return Colour
     */
    private function average(array $picture): array
    {
        $sum = [0.0, 0.0, 0.0];

        foreach ($picture as $pixel) {
            foreach ([0, 1, 2] as $channel) {
                $sum[$channel] += $pixel[$channel];
            }
        }

        return [$sum[0] / self::PIXELS, $sum[1] / self::PIXELS, $sum[2] / self::PIXELS];
    }

    /**
     * @param Pixels $picture
     * @param Pixels $drawn
     *
     * @return array{Shape, Colour}|null
     */
    private function nextShape(array $picture, array $drawn, Randomizer $chance): ?array
    {
        // Running sums along the pixels, so that a whole row of an ellipse is
        // read from its two ends.
        $wanted = [[0.0, 0.0, 0.0]];
        $gained = [0.0];
        $apart = [0.0];

        foreach ($picture as $at => $pixel) {
            $gain = 0.0;
            $distance = 0.0;
            $sums = [0.0, 0.0, 0.0];

            foreach ([0, 1, 2] as $channel) {
                $missing = $pixel[$channel] - self::HIDDEN * $drawn[$at][$channel];
                $off = $pixel[$channel] - $drawn[$at][$channel];
                $distance += $off * $off;
                $gain += $off * $off - $missing * $missing;
                $sums[$channel] = $wanted[$at][$channel] + $missing;
            }

            $wanted[] = $sums;
            $gained[] = $gained[$at] + $gain;
            $apart[] = $apart[$at] + $distance;
        }

        $best = null;
        $most = self::WORTH_LAYING;
        $consider = function (array $shape) use (&$best, &$most, $wanted, $gained): void {
            [$gain, $colour] = $this->worth($shape, $wanted, $gained);

            if ($gain > $most) {
                $most = $gain;
                $best = [$shape, $colour];
            }
        };

        for ($try = 0; $try < self::TRIED; $try++) {
            $at = $this->placeBeyond($apart, $chance->nextFloat() * $apart[self::PIXELS]);

            $consider([
                $this->step(($at % self::SIDE) / (self::SIDE - 1)),
                $this->step(intdiv($at, self::SIDE) / (self::SIDE - 1)),
                $chance->getInt(1, 18),
                $chance->getInt(1, 18),
                $chance->getInt(0, PictureSketch::ANGLES - 1),
            ]);
        }

        for ($try = 0; $try < self::NUDGED && $best !== null; $try++) {
            $shape = $best[0];
            $reach = $try < self::NUDGED / 2 ? 4 : 1;

            foreach ([0, 1, 2, 3] as $side) {
                $least = $side < 2 ? 0 : 1;
                $shape[$side] = max($least, min(PictureSketch::STEPS, $shape[$side] + $chance->getInt(-$reach, $reach)));
            }

            $turn = $shape[4] + $chance->getInt(-$reach, $reach) + PictureSketch::ANGLES;
            $shape[4] = $turn % PictureSketch::ANGLES;
            $consider($shape);
        }

        return $best;
    }

    private function step(float $along): int
    {
        return (int) round($along * PictureSketch::STEPS);
    }

    /** @param non-empty-list<float> $sums */
    private function placeBeyond(array $sums, float $reached): int
    {
        $low = 0;
        $high = self::PIXELS - 1;

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ($sums[$middle + 1] < $reached) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * How much closer an ellipse brings the sketch, and in which colour.
     *
     * @param Shape        $shape
     * @param list<Colour> $wanted
     * @param list<float>  $gained
     *
     * @return array{float, Colour}
     */
    private function worth(array $shape, array $wanted, array $gained): array
    {
        $covered = 0;
        $gain = $red = $green = $blue = 0.0;

        foreach ($this->spans($shape) as [$from, $to]) {
            $covered += $to - $from;
            $gain += $gained[$to] - $gained[$from];
            $red += $wanted[$to][0] - $wanted[$from][0];
            $green += $wanted[$to][1] - $wanted[$from][1];
            $blue += $wanted[$to][2] - $wanted[$from][2];
        }

        if ($covered === 0) {
            return [0.0, [0.0, 0.0, 0.0]];
        }

        $colour = [];

        foreach ([$red, $green, $blue] as $sum) {
            $tone = max(0.0, min(255.0, $sum / $covered / self::SHOWN));
            $gain += 2 * self::SHOWN * $tone * $sum - $covered * (self::SHOWN * $tone) ** 2;
            $colour[] = $tone;
        }

        return [$gain, $colour];
    }

    /**
     * The pixels an ellipse covers, as one run for each row it crosses.
     *
     * @param Shape $shape
     *
     * @return list<array{int, int}>
     */
    private function spans(array $shape): array
    {
        $unit = self::SIDE / PictureSketch::STEPS;
        $x = $shape[0] * $unit - 0.5;
        $y = $shape[1] * $unit - 0.5;
        $across = 1 / ($shape[2] * $unit) ** 2;
        $down = 1 / ($shape[3] * $unit) ** 2;
        $angle = $shape[4] * M_PI / PictureSketch::ANGLES;
        $cos = cos($angle);
        $sin = sin($angle);
        $a = $cos * $cos * $across + $sin * $sin * $down;
        $b = $cos * $sin * ($across - $down);
        $c = $sin * $sin * $across + $cos * $cos * $down;
        $reach = sqrt($a / ($a * $c - $b * $b));
        $spans = [];

        for ($row = max(0, (int) ceil($y - $reach)); $row <= min(self::SIDE - 1, (int) floor($y + $reach)); $row++) {
            $off = $row - $y;
            $width = sqrt(max(0.0, $b * $b * $off * $off - $a * ($c * $off * $off - 1)));
            $from = max(0, (int) ceil($x + (-$b * $off - $width) / $a));
            $to = min(self::SIDE - 1, (int) floor($x + (-$b * $off + $width) / $a));

            if ($to >= $from) {
                $spans[] = [$row * self::SIDE + $from, $row * self::SIDE + $to + 1];
            }
        }

        return $spans;
    }

    /**
     * The colours that, seen through one another, come closest together.
     *
     * @param Pixels      $picture
     * @param list<Shape> $shapes
     * @param Colour      $ground
     *
     * @return non-empty-list<array{int, int, int}> the ground's, then each ellipse's
     */
    private function settleColours(array $picture, array $shapes, array $ground): array
    {
        $layers = count($shapes) + 1;
        $over = array_fill(0, self::PIXELS, [0]);

        foreach ($shapes as $at => $shape) {
            foreach ($this->spans($shape) as [$from, $to]) {
                for ($pixel = $from; $pixel < $to; $pixel++) {
                    $over[$pixel][] = $at + 1;
                }
            }
        }

        $matrix = array_fill(0, $layers, array_fill(0, $layers, 0.0));
        $aims = array_fill(0, $layers, [0.0, 0.0, 0.0]);

        foreach ($over as $pixel => $stack) {
            $light = 1.0;
            $weights = [];

            foreach (array_reverse($stack) as $layer) {
                $weights[$layer] = $layer === 0 ? $light : $light * self::SHOWN;
                $light *= self::HIDDEN;
            }

            foreach ($weights as $one => $weight) {
                foreach ($weights as $other => $with) {
                    $matrix[$one][$other] += $weight * $with;
                }

                foreach ([0, 1, 2] as $channel) {
                    $aims[$one][$channel] += $weight * $picture[$pixel][$channel];
                }
            }
        }

        $colours = array_fill(0, $layers, $ground);

        // Each colour in turn takes its best value given the others, held to
        // what a screen can show.
        for ($round = 0; $round < 60; $round++) {
            for ($layer = 0; $layer < $layers; $layer++) {
                if ($matrix[$layer][$layer] <= 0.0) {
                    continue;
                }

                foreach ([0, 1, 2] as $channel) {
                    $left = $aims[$layer][$channel];

                    for ($other = 0; $other < $layers; $other++) {
                        if ($other !== $layer) {
                            $left -= $matrix[$layer][$other] * $colours[$other][$channel];
                        }
                    }

                    $colours[$layer][$channel] = max(0.0, min(255.0, $left / $matrix[$layer][$layer]));
                }
            }
        }

        return array_map(
            static fn(array $colour): array => [
                (int) round($colour[0] / 17),
                (int) round($colour[1] / 17),
                (int) round($colour[2] / 17),
            ],
            $colours,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\NewsReview\Domain\Picture;

use App\NewsReview\Domain\Picture\PictureSketch;
use App\NewsReview\Domain\Picture\SketchArtist;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SketchArtistTest extends TestCase
{
    public function test_a_plain_picture_needs_no_ellipse(): void
    {
        self::assertSame('1f80', (new SketchArtist())->sketch(self::picture(static fn(): array => [255.0, 136.0, 0.0]))->code);
    }

    public function test_a_disc_is_found_where_it_is_and_in_its_colour(): void
    {
        $disc = self::picture(static fn(float $x, float $y): array => ($x - 0.7) ** 2 + ($y - 0.3) ** 2 < 0.04
            ? [255.0, 0.0, 0.0]
            : [0.0, 0.0, 255.0]);

        $code = (new SketchArtist(1))->sketch($disc)->code;
        [$x, $y] = array_map(static fn(string $digit): float => (int) base_convert($digit, 36, 10) / PictureSketch::STEPS, [$code[4], $code[5]]);

        self::assertSame('100f', substr($code, 0, 4));
        self::assertEqualsWithDelta(0.7, $x, 0.06);
        self::assertEqualsWithDelta(0.3, $y, 0.06);
        self::assertStringStartsWith('f', substr($code, 9, 3));
    }

    public function test_more_ellipses_come_closer(): void
    {
        $scene = self::scene();
        $apart = array_map(
            static fn(int $ellipses): float => self::apart($scene, (new SketchArtist($ellipses))->sketch($scene)->code),
            [0, 4, 20],
        );

        self::assertGreaterThan($apart[1] * 1.5, $apart[0]);
        self::assertGreaterThan($apart[2] * 1.3, $apart[1]);
    }

    public function test_a_picture_always_gives_the_same_sketch(): void
    {
        $artist = new SketchArtist();
        $code = $artist->sketch(self::scene())->code;

        self::assertSame($code, $artist->sketch(self::scene())->code);
        self::assertSame(4 + 20 * 8, strlen($code));
    }

    public function test_another_size_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new SketchArtist())->sketch([[0.0, 0.0, 0.0]]);
    }

    #[DataProvider('foreignCodes')]
    public function test_what_is_not_a_code_is_refused(string $code): void
    {
        $this->expectException(\InvalidArgumentException::class);

        PictureSketch::fromCode($code);
    }

    /** @return iterable<string, array{string}> */
    public static function foreignCodes(): iterable
    {
        yield 'nothing' => [''];
        yield 'another version' => ['2fff'];
        yield 'half an ellipse' => ['1fffabcd'];
        yield 'a line more' => ["1fff\n"];
        yield 'markup' => ['1fff<svg/>00'];
    }

    /**
     * @param callable(float, float): array{float, float, float} $at
     *
     * @return list<array{float, float, float}>
     */
    private static function picture(callable $at): array
    {
        $pixels = [];

        for ($y = 0; $y < SketchArtist::SIDE; $y++) {
            for ($x = 0; $x < SketchArtist::SIDE; $x++) {
                $pixels[] = $at(($x + 0.5) / SketchArtist::SIDE, ($y + 0.5) / SketchArtist::SIDE);
            }
        }

        return $pixels;
    }

    /** @return list<array{float, float, float}> */
    private static function scene(): array
    {
        return self::picture(static fn(float $x, float $y): array => [
            127.0 + 127.0 * sin(9 * $x + 4 * $y),
            127.0 + 127.0 * cos(7 * $y * $x),
            255.0 * $y,
        ]);
    }

    /**
     * Draws a code as the site does, ellipse over ellipse.
     *
     * @param list<array{float, float, float}> $picture
     */
    private static function apart(array $picture, string $code): float
    {
        $colour = static fn(string $digits): array => array_map(static fn(string $digit): float => hexdec($digit) * 17.0, str_split($digits));
        $ellipses = array_map(static fn(string $part): array => [
            array_map(static fn(string $digit): int => (int) base_convert($digit, 36, 10), str_split(substr($part, 0, 5))),
            $colour(substr($part, 5)),
        ], strlen($code) > 4 ? str_split(substr($code, 4), 8) : []);
        $apart = 0.0;

        foreach ($picture as $at => $pixel) {
            $seen = $colour(substr($code, 1, 3));
            $x = ($at % SketchArtist::SIDE + 0.5) / SketchArtist::SIDE * PictureSketch::STEPS;
            $y = (intdiv($at, SketchArtist::SIDE) + 0.5) / SketchArtist::SIDE * PictureSketch::STEPS;

            foreach ($ellipses as [[$left, $top, $across, $down, $turn], $tint]) {
                $angle = $turn * M_PI / PictureSketch::ANGLES;
                $along = ($x - $left) * cos($angle) + ($y - $top) * sin($angle);
                $aside = ($y - $top) * cos($angle) - ($x - $left) * sin($angle);

                if (($along / $across) ** 2 + ($aside / $down) ** 2 <= 1) {
                    foreach ([0, 1, 2] as $channel) {
                        $seen[$channel] += PictureSketch::OPACITY * ($tint[$channel] - $seen[$channel]);
                    }
                }
            }

            foreach ([0, 1, 2] as $channel) {
                $apart += abs($pixel[$channel] - $seen[$channel]);
            }
        }

        return $apart;
    }
}

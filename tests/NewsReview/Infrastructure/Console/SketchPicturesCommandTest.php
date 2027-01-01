<?php

declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Console;

use App\NewsReview\Domain\Picture\PictureSquares;
use App\NewsReview\Domain\Picture\PictureUnreadable;
use App\NewsReview\Domain\Picture\SketchArtist;
use App\NewsReview\Domain\Snapshot\CurrentDayReader;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;
use App\NewsReview\Infrastructure\Console\SketchPicturesCommand;
use App\Tests\NewsReview\Infrastructure\Picture\HeldSketches;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[RequiresPhpExtension('gd')]
final class SketchPicturesCommandTest extends TestCase
{
    /** @var list<string> */
    public array $read = [];

    public function test_each_picture_is_sketched_once_and_a_broken_one_stops_nothing(): void
    {
        $sketches = new HeldSketches(['held' => '1fff']);
        $tester = $this->running($sketches);

        self::assertSame(Command::SUCCESS, $tester->execute(['--day' => '2026-12-31', '--days' => '2']));
        self::assertSame(['broken', '2026-12-31', '2026-12-30'], $this->read);
        self::assertSame(['held', '2026-12-31', '2026-12-30'], array_map(strval(...), array_keys($sketches->codes)));
        self::assertStringContainsString('2 picture(s) sketched, 1 unreadable', $tester->getDisplay());
    }

    public function test_the_day_still_running_is_read_from_its_own_reader(): void
    {
        $this->running(new HeldSketches())->execute(['--days' => '1']);

        self::assertSame(['running'], $this->read);
    }

    public function test_it_stops_at_the_most_it_may_fetch(): void
    {
        $this->running(new HeldSketches())->execute(['--day' => '2026-12-31', '--most' => '1']);

        self::assertCount(1, $this->read);
    }

    public function test_what_is_not_a_day_or_a_number_is_refused(): void
    {
        foreach ([['--day' => '2026-02-31'], ['--days' => '0'], ['--days' => '9999'], ['--most' => 'all']] as $asked) {
            self::assertSame(Command::INVALID, $this->running(new HeldSketches())->execute($asked));
        }
        self::assertSame([], $this->read);
    }

    private function running(HeldSketches $sketches): CommandTester
    {
        $settled = new class implements SnapshotReader {
            public function read(string $date, PublisherList $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array
            {
                return [['illustrations' => [['thumb' => 'held'], ['thumb' => 'broken'], ['thumb' => $date]]], ['illustrations' => []]];
            }
        };
        $current = new class implements CurrentDayReader {
            public function read(string $day, PublisherList $list): array
            {
                return [['illustrations' => [['thumb' => 'running']]]];
            }
        };
        $squares = new class($this) implements PictureSquares {
            public function __construct(private SketchPicturesCommandTest $test)
            {
            }

            public function read(string $address): array
            {
                $this->test->read[] = $address;

                return $address === 'broken'
                    ? throw new PictureUnreadable('not a picture')
                    : array_fill(0, SketchArtist::SIDE ** 2, [0.0, 0.0, 0.0]);
            }
        };

        return new CommandTester(new SketchPicturesCommand($settled, $current, $sketches, $squares, new SketchArtist(), 0));
    }
}

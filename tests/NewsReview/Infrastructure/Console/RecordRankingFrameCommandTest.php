<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Console;

use App\NewsReview\Domain\Homepage\HomepageSnapshot;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Infrastructure\Console\RecordRankingFrameCommand;
use App\Tests\NewsReview\Infrastructure\Homepage\InMemoryHomepageStore;
use App\Tests\NewsReview\Infrastructure\Replay\InMemoryRankingFrameStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class RecordRankingFrameCommandTest extends TestCase
{
    private const DAY  = '2026-12-21';
    private const LIST = PublisherList::FrenchMedia;

    public function test_a_ranking_that_has_not_moved_is_recorded_once(): void
    {
        $homepage = new InMemoryHomepageStore();
        $frames   = new InMemoryRankingFrameStore();

        $this->serve($homepage, '09:00:00', self::places([['a', 90], ['b', 40]]));
        $this->record($homepage, $frames);

        // A second cycle finds the same counts: nothing to record.
        $this->serve($homepage, '09:01:00', self::places([['a', 90], ['b', 40]]));
        $this->record($homepage, $frames);

        self::assertCount(1, $frames->recorded[self::LIST->value . ':' . Ranking::FirstSighting->value]);
    }

    public function test_a_counter_going_up_is_a_frame(): void
    {
        $homepage = new InMemoryHomepageStore();
        $frames   = new InMemoryRankingFrameStore();

        $this->serve($homepage, '09:00:00', self::places([['a', 90], ['b', 40]]));
        $this->record($homepage, $frames);

        $this->serve($homepage, '09:01:00', self::places([['a', 90], ['b', 41]]));
        $this->record($homepage, $frames);

        self::assertCount(2, $frames->recorded[self::LIST->value . ':' . Ranking::FirstSighting->value]);
    }

    public function test_an_exact_moment_resolves_to_the_frame_in_force(): void
    {
        $homepage = new InMemoryHomepageStore();
        $frames   = new InMemoryRankingFrameStore();

        $this->serve($homepage, '09:00:00', self::places([['a', 90], ['b', 40]]));
        $this->record($homepage, $frames);
        $this->serve($homepage, '09:30:00', self::places([['b', 95], ['a', 90]]));
        $this->record($homepage, $frames);

        // Asked for a minute no frame was written in, between the two.
        $frame = $frames->at(self::LIST, Ranking::FirstSighting, self::moment('09:17:00'));

        self::assertNotNull($frame);
        self::assertSame('a', $frame->places[0]->publicationId);
        self::assertSame(self::moment('09:00:00')->format(\DateTimeInterface::ATOM), $frame->snapshotAt->format(\DateTimeInterface::ATOM));
    }

    public function test_a_moment_before_the_first_frame_resolves_to_nothing(): void
    {
        $homepage = new InMemoryHomepageStore();
        $frames   = new InMemoryRankingFrameStore();

        $this->serve($homepage, '09:00:00', self::places([['a', 90]]));
        $this->record($homepage, $frames);

        self::assertNull($frames->at(self::LIST, Ranking::FirstSighting, self::moment('08:59:00')));
    }

    public function test_only_a_change_of_lead_counts_as_one(): void
    {
        $homepage = new InMemoryHomepageStore();
        $frames   = new InMemoryRankingFrameStore();

        $this->serve($homepage, '09:00:00', self::places([['a', 90], ['b', 40]]));
        $this->record($homepage, $frames);

        // The lead holds; only the post behind it gains.
        $this->serve($homepage, '09:10:00', self::places([['a', 90], ['b', 80]]));
        $this->record($homepage, $frames);

        // Now it changes hands.
        $this->serve($homepage, '09:20:00', self::places([['b', 95], ['a', 90]]));
        $this->record($homepage, $frames);

        $changes = $frames->leadChanges(
            self::LIST,
            Ranking::FirstSighting,
            self::moment('00:00:00'),
            self::moment('23:59:00'),
        );

        self::assertCount(2, $changes);
        self::assertSame(self::moment('09:00:00')->format('H:i'), $changes[0]->format('H:i'));
        self::assertSame(self::moment('09:20:00')->format('H:i'), $changes[1]->format('H:i'));
    }

    public function test_a_publication_trajectory_follows_it_across_frames(): void
    {
        $homepage = new InMemoryHomepageStore();
        $frames   = new InMemoryRankingFrameStore();

        $this->serve($homepage, '09:00:00', self::places([['a', 90], ['b', 40]]));
        $this->record($homepage, $frames);
        $this->serve($homepage, '09:20:00', self::places([['b', 95], ['a', 90]]));
        $this->record($homepage, $frames);

        $trajectory = $frames->trajectory(
            self::LIST,
            Ranking::FirstSighting,
            'b',
            self::moment('00:00:00'),
            self::moment('23:59:00'),
        );

        self::assertCount(2, $trajectory);
        self::assertSame(2, $trajectory[0]['place']);
        self::assertSame(1, $trajectory[1]['place']);
    }

    public function test_nothing_served_records_nothing(): void
    {
        $frames = new InMemoryRankingFrameStore();

        $this->record(new InMemoryHomepageStore(), $frames);

        self::assertSame([], $frames->recorded);
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function serve(InMemoryHomepageStore $homepage, string $time, array $rows): void
    {
        $homepage->write(
            self::LIST,
            Ranking::FirstSighting,
            new HomepageSnapshot(self::DAY, self::moment($time), $rows),
        );
    }

    private function record(InMemoryHomepageStore $homepage, InMemoryRankingFrameStore $frames): void
    {
        $tester = new CommandTester(new RecordRankingFrameCommand($homepage, $frames));
        $tester->execute(['--list' => self::LIST->value]);
        $tester->assertCommandIsSuccessful();
    }

    /**
     * @param  array<int, array{0: string, 1: int}> $ordered
     * @return array<int, array<string, mixed>>
     */
    private static function places(array $ordered): array
    {
        return array_map(static fn (array $pair): array => [
            'publicationId' => $pair[0],
            'screenName'    => 'media-' . $pair[0],
            'text'          => 'a post',
            'reposts'       => $pair[1],
            'likes'         => $pair[1] * 2,
            'replies'       => 0,
            'date'          => self::DAY . 'T08:00:00+01:00',
            'url'           => 'https://example.org/' . $pair[0],
        ], $ordered);
    }

    private static function moment(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::DAY . ' ' . $time, new \DateTimeZone('Europe/Paris'));
    }
}

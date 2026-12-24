<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Console;

use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Infrastructure\Console\BustHighlightsCacheCommand;
use App\NewsReview\Infrastructure\Repository\CacheKey\HighlightCacheKey;
use App\NewsReview\Infrastructure\Repository\CacheKey\HighlightCacheKeys;
use App\Tests\NewsReview\Infrastructure\Cache\InMemoryHighlightCacheStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BustHighlightsCacheCommandTest extends TestCase
{
    private const DAY   = '2026-12-23';
    private const OTHER = '2026-12-22';

    private InMemoryHighlightCacheStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryHighlightCacheStore();
    }

    public function test_it_drops_the_readings_of_the_day_it_was_given(): void
    {
        $this->cacheDay(self::DAY);

        $tester = $this->bust(['--day' => self::DAY]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame([], $this->store->keys());
    }

    public function test_it_leaves_every_other_day_alone(): void
    {
        $this->cacheDay(self::DAY);
        $this->cacheDay(self::OTHER);

        $this->bust(['--day' => self::DAY]);

        self::assertNotSame([], $this->store->keys());
        foreach ($this->store->keys() as $key) {
            self::assertContains($key, HighlightCacheKeys::ofDay(self::OTHER));
        }
    }

    public function test_it_leaves_another_list_alone(): void
    {
        $this->cacheDay(self::DAY);

        $this->bust(['--day' => self::DAY, '--list' => PublisherList::CoopMedias->value]);

        $left = $this->store->keys();

        self::assertNotSame([], $left);
        self::assertSame(
            [],
            array_intersect($left, HighlightCacheKeys::ofDay(self::DAY, PublisherList::CoopMedias)),
        );
    }

    public function test_a_dry_run_reports_what_it_would_drop_and_drops_nothing(): void
    {
        $this->cacheDay(self::DAY);
        $before = $this->store->keys();

        $tester = $this->bust(['--day' => self::DAY, '--dry-run' => true]);

        self::assertStringContainsString('would drop', $tester->getDisplay());
        self::assertSame($before, $this->store->keys());
    }

    public function test_it_reports_only_the_readings_that_were_there(): void
    {
        $keys = HighlightCacheKeys::ofDay(self::DAY);
        $this->store->write($keys[0], '[{"status":"one"}]');

        $tester = $this->bust(['--day' => self::DAY]);

        self::assertStringContainsString('1 cached reading(s) of ' . self::DAY, $tester->getDisplay());
    }

    public function test_it_drops_a_reading_cached_empty_whatever_day_it_holds(): void
    {
        $keys = HighlightCacheKeys::ofDay(self::DAY);
        $this->store->write($keys[0], '[]');
        $this->store->write($keys[1], '[{"status":"one"}]');

        $tester = $this->bust(['--empty' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame([$keys[1]], $this->store->keys());
    }

    /**
     * The homepage is stored under the same `highlights:` namespace and is
     * served strictly from what is stored, so a sweep that reached it would
     * blank the homepage until the next warm.
     */
    public function test_the_empty_sweep_never_reaches_the_homepage(): void
    {
        $this->store->write('highlights:homepage:v1:fr:first-sighting', '');
        $this->store->write(HighlightCacheKey::SETTLED_PREFIX . 'abc', '[]');

        $this->bust(['--empty' => true]);

        self::assertSame(['highlights:homepage:v1:fr:first-sighting'], $this->store->keys());
    }

    public function test_it_refuses_a_day_and_the_empty_sweep_together(): void
    {
        $tester = $this->bust(['--day' => self::DAY, '--empty' => true]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
    }

    public function test_it_refuses_to_run_without_a_day(): void
    {
        $tester = $this->bust([]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
    }

    public function test_it_refuses_something_that_is_not_a_day(): void
    {
        $tester = $this->bust(['--day' => '23/12/2026']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
    }

    public function test_it_refuses_a_list_it_does_not_serve(): void
    {
        $tester = $this->bust(['--day' => self::DAY, '--list' => 'le-monde']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
    }

    public function test_it_drops_only_the_page_sizes_it_was_given(): void
    {
        $this->cacheDay(self::DAY);

        $this->bust(['--day' => self::DAY, '--items-per-page' => '10']);

        $left = $this->store->keys();

        self::assertSame([], array_intersect($left, HighlightCacheKeys::ofDay(self::DAY, null, [10])));
        self::assertNotSame([], array_intersect($left, HighlightCacheKeys::ofDay(self::DAY, null, [25])));
    }

    /** @param array<string, mixed> $input */
    private function bust(array $input): CommandTester
    {
        $tester = new CommandTester(new BustHighlightsCacheCommand($this->store));
        $tester->execute($input);

        return $tester;
    }

    private function cacheDay(string $day): void
    {
        foreach (HighlightCacheKeys::ofDay($day) as $key) {
            $this->store->write($key, '[{"status":"one"}]');
        }
    }
}

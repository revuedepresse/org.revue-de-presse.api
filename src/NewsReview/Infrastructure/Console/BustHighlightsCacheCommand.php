<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Console;

use App\NewsReview\Domain\Cache\HighlightCacheStore;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Infrastructure\Repository\CacheKey\HighlightCacheKey;
use App\NewsReview\Infrastructure\Repository\CacheKey\HighlightCacheKeys;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('highlights:cache:bust', 'Drop cached readings of the highlights endpoint, by day or wherever one was cached empty')]
final class BustHighlightsCacheCommand extends Command
{
    /**
     * What an empty reading looks like on the wire. A day served empty by
     * mistake is cached under a key that names no date, so it cannot be found
     * by day: this is what finds it without touching a reading that holds
     * posts.
     */
    private const EMPTY_READINGS = ['', '[]'];

    public function __construct(
        private readonly HighlightCacheStore $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('day', null, InputOption::VALUE_REQUIRED, 'The day to drop, as Y-m-d')
            ->addOption('list', null, InputOption::VALUE_REQUIRED, 'Only this list, instead of every one')
            ->addOption(
                'items-per-page',
                null,
                InputOption::VALUE_REQUIRED,
                'The page sizes to drop, comma separated',
                implode(',', HighlightCacheKeys::PAGE_SIZES),
            )
            ->addOption('empty', null, InputOption::VALUE_NONE, 'Drop the readings cached as empty, whatever day they hold')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would be dropped, and drop nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io  = new SymfonyStyle($input, $output);
        $dry = (bool) $input->getOption('dry-run');

        $dayOption = $input->getOption('day');
        $day       = is_string($dayOption) ? $dayOption : '';
        $empty     = (bool) $input->getOption('empty');

        if ($empty && $day !== '') {
            $io->error('--empty drops readings by what they hold and --day by which day they hold: ask for one or the other');

            return Command::INVALID;
        }

        try {
            $keys = $empty ? $this->emptyReadings() : $this->readingsOfDay($day, $input);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        } catch (\Throwable $exception) {
            $io->error(sprintf('the highlights cache could not be read: %s', $exception->getMessage()));

            return Command::FAILURE;
        }

        $dropped = 0;

        foreach ($keys as $key) {
            if ($dry) {
                $io->writeln(sprintf('  <comment>would drop</comment> %s', $key));
                ++$dropped;

                continue;
            }

            if ($this->store->forget($key)) {
                $io->writeln(sprintf('  <info>dropped</info> %s', $key));
                ++$dropped;
            }
        }

        $io->success(sprintf(
            '%d cached reading(s) %s',
            $dropped,
            $empty ? 'cached empty' : sprintf('of %s', $day),
        ));

        return Command::SUCCESS;
    }

    /**
     * The keys of one day that are actually there. Enumerating a day yields
     * every query that reaches it, most of which nobody ever asked for.
     *
     * @return array<int, string>
     */
    private function readingsOfDay(string $day, InputInterface $input): array
    {
        if ($day === '') {
            throw new \InvalidArgumentException('--day is expected, as Y-m-d, unless --empty is asked for');
        }

        try {
            $parsed = (new \DateTimeImmutable($day))->format('Y-m-d');
        } catch (\Throwable) {
            $parsed = '';
        }

        if ($parsed !== $day) {
            throw new \InvalidArgumentException(sprintf('%s is not a day, as Y-m-d', $day));
        }

        $listOption = $input->getOption('list');
        $list       = is_string($listOption) && $listOption !== ''
            ? PublisherList::fromQuery($listOption)
            : null;

        $sizesOption = $input->getOption('items-per-page');
        $sizes       = array_values(array_filter(array_map(
            static fn(string $size): int => (int) trim($size),
            explode(',', is_string($sizesOption) ? $sizesOption : ''),
        )));

        if ($sizes === []) {
            throw new \InvalidArgumentException('--items-per-page holds no page size');
        }

        return array_values(array_filter(
            HighlightCacheKeys::ofDay($day, $list, $sizes),
            fn(string $key): bool => $this->store->has($key),
        ));
    }

    /**
     * Only the two keyspaces the endpoint reads through. The homepage is
     * stored under the same `highlights:` namespace and is served strictly
     * from what is stored, so a sweep that reached it would blank the
     * homepage until the next warm.
     *
     * @return array<int, string>
     */
    private function emptyReadings(): array
    {
        $empty = [];

        foreach (HighlightCacheKey::PREFIXES as $prefix) {
            foreach ($this->store->keysMatching($prefix . '*') as $key) {
                if (in_array((string) $this->store->read($key), self::EMPTY_READINGS, true)) {
                    $empty[] = $key;
                }
            }
        }

        return $empty;
    }
}

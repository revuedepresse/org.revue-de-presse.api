<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Console;

use App\NewsReview\Domain\Homepage\HomepageSnapshot;
use App\NewsReview\Domain\Homepage\HomepageStore;
use App\NewsReview\Domain\Model\HighlightDto;
use App\NewsReview\Domain\Snapshot\Filter\HighlightFilters;
use App\NewsReview\Domain\Snapshot\Filter\HighlightNormalizer;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('homepage:warm', 'Compute the homepage payload for every list and ranking, and store it for serving')]
final class WarmHomepageCommand extends Command
{
    public function __construct(
        private readonly SnapshotReader $reader,
        private readonly HighlightFilters $filters,
        private readonly HighlightNormalizer $normalizer,
        private readonly HomepageStore $store,
    ) {
        parent::__construct();
    }

    /**
     * How many the homepage shows, and so also how many a day needs before it
     * is worth showing: a top ten drawn from a handful of posts is not a
     * ranking, and until the day has this many the day before is served.
     */
    private const HOMEPAGE_SIZE = 10;

    protected function configure(): void
    {
        $this
            ->addOption('day', null, InputOption::VALUE_REQUIRED, 'The day to compute, as Y-m-d; defaults to today in Europe/Paris')
            ->addOption('minimum', null, InputOption::VALUE_REQUIRED, 'Rows the day needs before it replaces the day before', (string) self::HOMEPAGE_SIZE)
            ->addOption('list', null, InputOption::VALUE_REQUIRED, 'Only this list, instead of every one');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $dayOption = $input->getOption('day');
        $day = is_string($dayOption) && $dayOption !== ''
            ? $dayOption
            : (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Paris')))->format('Y-m-d');

        $minimumOption = $input->getOption('minimum');
        $minimum = is_numeric($minimumOption) ? max(1, (int) $minimumOption) : self::HOMEPAGE_SIZE;

        try {
            $dayBefore = (new \DateTimeImmutable($day, new \DateTimeZone('Europe/Paris')))
                ->modify('-1 day')
                ->format('Y-m-d');
        } catch (\Throwable) {
            $io->error(sprintf('%s is not a day', $day));

            return Command::INVALID;
        }

        $listOption = $input->getOption('list');
        try {
            $lists = is_string($listOption) && $listOption !== ''
                ? [PublisherList::fromQuery($listOption)]
                : PublisherList::cases();
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        }

        $computedAt = new \DateTimeImmutable();
        $written    = 0;

        foreach ($lists as $list) {
            foreach (Ranking::cases() as $ranking) {
                $rows    = $this->rowsFor($day, $list, $ranking);
                $showing = $day;

                if (count($rows) < $minimum) {
                    $rows    = $this->rowsFor($dayBefore, $list, $ranking);
                    $showing = $dayBefore;
                }

                // Nothing to show on either day leaves whatever is stored in
                // place: an empty write would blank the homepage until the next
                // sweep, which is the outage this endpoint exists to prevent.
                if ($rows === []) {
                    $io->writeln(sprintf('  <comment>kept</comment> %s / %s: nothing for %s or %s', $list->value, $ranking->value, $day, $dayBefore));

                    continue;
                }

                // Nothing downstream trims this: the operation serves what is
                // stored, so what is stored is the page.
                $page = array_slice($rows, 0, self::HOMEPAGE_SIZE);

                $this->store->write($list, $ranking, new HomepageSnapshot($showing, $computedAt, $page));
                ++$written;
                $io->writeln(sprintf(
                    '  <info>warmed</info> %s / %s: %d rows for %s%s',
                    $list->value,
                    $ranking->value,
                    count($page),
                    $showing,
                    $showing === $day ? '' : sprintf(' (%s has under %d)', $day, $minimum),
                ));
            }
        }

        $io->success(sprintf('%d homepage payload(s) stored', $written));

        return Command::SUCCESS;
    }

    /** @return array<int, array<string, mixed>> */
    private function rowsFor(string $day, PublisherList $list, Ranking $ranking): array
    {
        $snapshot = $this->reader->read($day, $list, $ranking);
        $statuses = $snapshot['statuses'] ?? $snapshot;
        if (!is_array($statuses)) {
            return [];
        }

        // The homepage asks one question, so the filters are fixed here rather
        // than read from a request: whatever the warmer applies is what every
        // visitor gets.
        $filtered = $this->filters->apply(array_values($statuses), [
            'includeRetweets' => false,
            'distinctSources' => true,
            'excludeMedia'    => true,
            'list'            => $list,
            'ranking'         => $ranking,
        ]);

        return array_map(
            fn(array $raw): array => (array) $this->normalizer->toDto($raw),
            $filtered,
        );
    }
}

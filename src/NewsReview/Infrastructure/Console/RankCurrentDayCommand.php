<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Console;

use App\NewsReview\Domain\EndOfDay\EndOfDayRebuilder;
use App\NewsReview\Domain\EndOfDay\ParisDay;
use App\NewsReview\Domain\EndOfDay\RankedPost;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\UnknownPublisherList;
use App\NewsReview\Infrastructure\EndOfDay\DbalEndOfDayRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Ranks the day that is still running, as it stands at a given instant.
 *
 * The stored snapshots are written once the day is over, so there is no way to
 * see what the day in progress looks like, or to tell when it has enough to be
 * worth showing. This ranks it from the same like and repost times the
 * end-of-day rebuild uses, and reports whether the homepage would show it yet.
 */
#[AsCommand('highlights:current-day', 'Rank the day in progress as it stands now, and say whether the homepage would show it')]
final class RankCurrentDayCommand extends Command
{
    private const HOMEPAGE_SIZE = 10;

    public function __construct(
        private readonly EndOfDayRebuilder $rebuilder,
        private readonly DbalEndOfDayRepository $repository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('day', null, InputOption::VALUE_REQUIRED, 'Calendar day in Europe/Paris; defaults to today')
            ->addOption('as-of', null, InputOption::VALUE_REQUIRED, 'Measure the day as it stood at this time; defaults to now')
            ->addOption('list', null, InputOption::VALUE_REQUIRED, 'Publisher list: fr, coop-medias, fr-coop-medias, or all', 'all');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $paris = new \DateTimeZone('Europe/Paris');

        $dayOption = $input->getOption('day');
        $date = is_string($dayOption) && $dayOption !== ''
            ? $dayOption
            : (new \DateTimeImmutable('today', $paris))->format('Y-m-d');

        $asOfOption = $input->getOption('as-of');
        try {
            $asOf = is_string($asOfOption) && $asOfOption !== ''
                ? new \DateTimeImmutable($asOfOption, $paris)
                : new \DateTimeImmutable('now', $paris);
        } catch (\Throwable) {
            $io->error(sprintf('"%s" is not a time.', (string) $asOfOption));

            return Command::INVALID;
        }

        $listOption = (string) $input->getOption('list');

        try {
            $day = ParisDay::upTo($date, $asOf);
            // Each list is its own homepage, and they do not fill at the same
            // rate, so each is asked separately and answered separately.
            $lists = $listOption === 'all'
                ? PublisherList::cases()
                : [PublisherList::fromQuery($listOption)];
        } catch (\InvalidArgumentException | UnknownPublisherList $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        }

        $at      = $asOf->setTimezone($paris)->format('H:i');
        $verdict = [];

        foreach ($lists as $list) {
            $candidates = $this->repository->candidates($day, $list);
            $topTen     = $this->rebuilder->rebuild($day, $candidates)->topTen('now');
            $filled     = count($topTen);

            $io->section(sprintf('%s, %s list, as it stood at %s (Paris)', $day->date(), $list->value, $at));

            $io->table(
                ['#', 'account', 'reposts', 'likes', 'post'],
                array_map(
                    static fn(RankedPost $post, int $rank): array => [$rank + 1, $post->handle, $post->reposts, $post->likes, $post->uri],
                    $topTen,
                    array_keys($topTen),
                ),
            );

            $io->writeln(sprintf('  %d candidate post(s) published that day', count($candidates)));

            $verdict[] = [
                $list->value,
                sprintf('%d of %d', $filled, self::HOMEPAGE_SIZE),
                $filled >= self::HOMEPAGE_SIZE ? 'today' : 'the day before',
            ];
        }

        $io->section(sprintf('What each homepage would show at %s', $at));
        $io->table(['list', 'places filled', 'would show'], $verdict);

        $ready = array_filter($verdict, static fn(array $row): bool => $row[2] === 'today');

        if ($ready === []) {
            $io->note(sprintf('No list has %d places filled: every homepage would still be showing the day before.', self::HOMEPAGE_SIZE));

            return Command::SUCCESS;
        }

        $io->success(sprintf('%d of %d list(s) would show the day in progress.', count($ready), count($verdict)));

        return Command::SUCCESS;
    }
}

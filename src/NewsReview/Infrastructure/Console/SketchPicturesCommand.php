<?php

declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Console;

use App\NewsReview\Domain\Picture\PictureSketches;
use App\NewsReview\Domain\Picture\PictureSquares;
use App\NewsReview\Domain\Picture\PictureUnreadable;
use App\NewsReview\Domain\Picture\SketchArtist;
use App\NewsReview\Domain\Picture\SketchedRecords;
use App\NewsReview\Domain\Snapshot\CurrentDayReader;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('pictures:sketch', 'Sketch the pictures of the posts each list ranks, for the days given')]
final class SketchPicturesCommand extends Command
{
    private const MOST_DAYS = 366;

    public function __construct(
        private readonly SnapshotReader $settled,
        private readonly CurrentDayReader $running,
        private readonly PictureSketches $sketches,
        private readonly PictureSquares $squares,
        private readonly SketchArtist $artist,
        private readonly int $pauseMicroseconds = 100_000,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('day', null, InputOption::VALUE_REQUIRED, 'The last day, as Y-m-d; defaults to today in Europe/Paris')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'How many days to cover, up to that one', '2')
            ->addOption('most', null, InputOption::VALUE_REQUIRED, 'How many pictures to fetch before stopping', '500');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!function_exists('imagecreatefromstring')) {
            $io->error('The gd extension is needed to read pictures.');

            return Command::FAILURE;
        }

        $paris = new \DateTimeZone('Europe/Paris');
        $today = (new \DateTimeImmutable('today', $paris))->format('Y-m-d');
        $asked = $input->getOption('day') ?? $today;
        $last = is_string($asked) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $asked, $paris) : false;
        $days = filter_var($input->getOption('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MOST_DAYS]]);
        $most = filter_var($input->getOption('most'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($last === false || $last->format('Y-m-d') !== $asked || $days === false || $most === false) {
            $io->error(sprintf('--day is a day, --days a number up to %d and --most a number.', self::MOST_DAYS));

            return Command::INVALID;
        }

        $drawn = 0;
        $unreadable = [];

        for ($back = 0; $back < $days; $back++) {
            $day = $last->modify(sprintf('-%d days', $back))->format('Y-m-d');
            $addresses = $this->addressesOn($day, $day === $today);

            $held = array_map(strval(...), array_keys($this->sketches->of($addresses)));

            foreach (array_diff($addresses, $held, $unreadable) as $address) {
                if ($drawn + count($unreadable) >= $most) {
                    break 2;
                }

                try {
                    $this->sketches->keep($address, $this->artist->sketch($this->squares->read($address)));
                    $drawn++;
                } catch (PictureUnreadable $failed) {
                    $unreadable[] = $address;
                    $io->writeln(sprintf('  %s: %s', $address, $failed->getMessage()), OutputInterface::VERBOSITY_VERBOSE);
                }

                usleep($this->pauseMicroseconds);
            }
        }

        $io->success(sprintf('%d picture(s) sketched, %d unreadable', $drawn, count($unreadable)));

        return Command::SUCCESS;
    }

    /** @return list<string> */
    private function addressesOn(string $day, bool $running): array
    {
        $addresses = [];

        foreach (PublisherList::cases() as $list) {
            $readings = $running ? [$this->running->read($day, $list)] : array_map(
                fn(Ranking $ranking): array => $this->settled->read($day, $list, $ranking),
                Ranking::cases(),
            );

            foreach ($readings as $reading) {
                $records = $reading['statuses'] ?? $reading;
                $records = array_filter(is_array($records) ? $records : [], is_array(...));
                array_push($addresses, ...SketchedRecords::addressesIn($records));
            }
        }

        return array_values(array_unique($addresses));
    }
}

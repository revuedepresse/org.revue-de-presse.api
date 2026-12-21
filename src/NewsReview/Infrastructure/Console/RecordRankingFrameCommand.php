<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Console;

use App\NewsReview\Domain\Homepage\HomepageStore;
use App\NewsReview\Domain\Model\HighlightDtoHydrator;
use App\NewsReview\Domain\Replay\RankingFrame;
use App\NewsReview\Domain\Replay\RankingFrameStore;
use App\NewsReview\Domain\Replay\RankingPlace;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('ranking:record-frame', 'Record the ranking each list is currently serving, when it differs from the last recorded one')]
final class RecordRankingFrameCommand extends Command
{
    public function __construct(
        private readonly HomepageStore $homepage,
        private readonly RankingFrameStore $frames,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('list', null, InputOption::VALUE_REQUIRED, 'Only this list, instead of every one');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $only = $input->getOption('list');
        if (is_string($only) && $only !== '' && PublisherList::tryFrom($only) === null) {
            $io->error(sprintf('%s is not a list', $only));

            return Command::INVALID;
        }

        $recorded = 0;
        $unchanged = 0;

        foreach (PublisherList::cases() as $list) {
            if (is_string($only) && $only !== '' && $list->value !== $only) {
                continue;
            }

            foreach (Ranking::cases() as $ranking) {
                $served = $this->homepage->read($list, $ranking);
                if ($served === null) {
                    continue;
                }

                $places = [];
                foreach (HighlightDtoHydrator::fromRows($served->rows) as $index => $highlight) {
                    $places[] = new RankingPlace(
                        $index + 1,
                        $highlight->publicationId,
                        $highlight->reposts,
                        $highlight->likes,
                    );
                }

                $frame = new RankingFrame($served->computedAt, $served->day, $places);

                if ($this->frames->record($list, $ranking, $frame)) {
                    $recorded++;
                    $io->writeln(sprintf(
                        '  recorded %s/%s at %s',
                        $list->value,
                        $ranking->value,
                        $served->computedAt->format(\DateTimeInterface::ATOM),
                    ));

                    continue;
                }

                $unchanged++;
            }
        }

        $io->success(sprintf('%d frame(s) recorded, %d unchanged', $recorded, $unchanged));

        return Command::SUCCESS;
    }
}

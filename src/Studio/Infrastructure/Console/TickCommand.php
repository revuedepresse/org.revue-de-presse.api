<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Console;

use App\Studio\Infrastructure\Database\Accounts;
use App\Studio\Infrastructure\Database\Publications;
use App\Studio\Infrastructure\Database\Renders;
use App\Studio\Infrastructure\Database\Sessions;
use App\Studio\Infrastructure\Publisher;
use App\Studio\Infrastructure\TikTok\Connections;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('studio:tick', 'Send the studio posts that are due, follow those on their way, and clear what has ended; run every minute')]
final class TickCommand extends Command
{
    private const IDLE_SECONDS = 30 * 86_400;

    public function __construct(
        private readonly Publisher $publisher,
        private readonly Publications $publications,
        private readonly Renders $renders,
        private readonly Sessions $sessions,
        private readonly Accounts $accounts,
        private readonly Connections $connections,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->publisher->sendDue();
        $this->publisher->followAll();
        foreach ($this->accounts->idleSince($this->clock->now()->getTimestamp() - self::IDLE_SECONDS) as $did) {
            $this->connections->disconnect($did);
        }
        $this->renders->tidy();
        $this->sessions->forgetEnded();
        $this->publications->forgetOld();
        $this->accounts->forgetIdle();

        return Command::SUCCESS;
    }
}

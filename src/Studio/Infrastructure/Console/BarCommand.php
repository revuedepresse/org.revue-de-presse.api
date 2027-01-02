<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Console;

use App\Studio\Infrastructure\Database\Accounts;
use App\Studio\Infrastructure\TikTok\Connections;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('studio:bar', 'Close the studio to a Bluesky account, cancel its scheduled posts and disconnect its TikTok account')]
final class BarCommand extends Command
{
    public function __construct(private readonly Accounts $accounts, private readonly Connections $connections)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('account', InputArgument::REQUIRED, 'The identifier (did:…), or the handle of somebody who has signed in')
            ->addOption('lift', null, InputOption::VALUE_NONE, 'Open the studio to the account again');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = ltrim((string) $input->getArgument('account'), '@');
        $did = $this->accounts->named($name) ?? (str_starts_with($name, 'did:') ? $name : null);
        if ($did === null) {
            $output->writeln('<error>Nobody signed in under that handle. Give the did instead.</error>');

            return Command::FAILURE;
        }
        if ($input->getOption('lift')) {
            $this->accounts->readmit($did);
            $output->writeln("$did may use the studio again.");

            return Command::SUCCESS;
        }
        $this->accounts->bar($did);
        $this->connections->disconnect($did);
        $output->writeln("$did is barred, and nothing of theirs is left to go out.");

        return Command::SUCCESS;
    }
}

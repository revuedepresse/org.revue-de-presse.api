<?php
declare(strict_types=1);

namespace App\Threads\Infrastructure\Console;

use App\Threads\Infrastructure\Media\FilesystemMediaOffers;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    'threads:media:offer',
    'Offer a local file for download under an unguessable, expiring URL',
)]
final class OfferThreadsMediaCommand extends Command
{
    public function __construct(
        private readonly FilesystemMediaOffers $offers,
        private readonly string $publicBaseUrl,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::OPTIONAL, 'The file to offer; omitted with --prune')
            ->addOption('ttl', null, InputOption::VALUE_REQUIRED, 'Seconds the URL stays valid', '3600')
            ->addOption('content-type', null, InputOption::VALUE_REQUIRED, 'Served content type', 'video/mp4')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'A note kept beside the offer')
            ->addOption('prune', null, InputOption::VALUE_NONE, 'Remove expired offers and stop');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('prune')) {
            $removed = $this->offers->prune(new \DateTimeImmutable('now'));
            $io->success(sprintf('%d expired offer(s) removed.', count($removed)));

            return Command::SUCCESS;
        }

        $file = $input->getArgument('file');
        if ($file === null) {
            $io->error('Give a file to offer, or --prune to sweep what has expired.');

            return Command::INVALID;
        }

        $ttl = (int) $input->getOption('ttl');
        if ($ttl < 60) {
            $io->error('--ttl must be at least 60 seconds.');

            return Command::INVALID;
        }

        try {
            $offer = $this->offers->offer(
                (string) $file,
                (string) $input->getOption('content-type'),
                $ttl,
                $input->getOption('note') === null ? null : (string) $input->getOption('note'),
            );
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $url = rtrim($this->publicBaseUrl, '/') . '/api/threads/media/' . $offer->token;

        $io->success(sprintf(
            '%s offered until %s.',
            $this->humanSize($offer->sizeInBytes),
            $offer->expiresAt->format('Y-m-d H:i:s T'),
        ));
        $output->writeln($url);

        return Command::SUCCESS;
    }

    private function humanSize(int $bytes): string
    {
        return $bytes >= 1_048_576
            ? sprintf('%.1f MB', $bytes / 1_048_576)
            : sprintf('%d bytes', $bytes);
    }
}

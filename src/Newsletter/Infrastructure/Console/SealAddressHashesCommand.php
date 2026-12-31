<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Console;

use App\Newsletter\Infrastructure\Crypto\AddressHashKey;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('newsletter:seal-address-hashes', 'Seal the stored address hashes with NEWSLETTER_ADDRESS_HASH_KEY; safe to run again')]
final class SealAddressHashesCommand extends Command
{
    private const COLUMNS = [
        'newsletter_subscribers' => 'email_hash',
        'newsletter_mail_delivery' => 'recipient_hash',
        'newsletter_confirmation_mail' => 'mailbox_hash',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly AddressHashKey $key,
    ) { parent::__construct(); }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->key->isSet()) {
            $io->error('Set NEWSLETTER_ADDRESS_HASH_KEY before running this command.');

            return Command::INVALID;
        }

        $sealed = $this->connection->transactional(fn (): array => $this->sealAll());
        foreach ($sealed as $table => $rows) {
            $io->writeln(sprintf('%s: %d row(s) sealed', $table, $rows));
        }

        return Command::SUCCESS;
    }

    /** @return array<string, int> */
    private function sealAll(): array
    {
        $sealed = [];
        foreach (self::COLUMNS as $table => $column) {
            $sealed[$table] = 0;
            $open = $this->connection->fetchFirstColumn(
                sprintf('SELECT DISTINCT %1$s FROM %2$s WHERE %1$s NOT LIKE :sealed', $column, $table),
                ['sealed' => AddressHashKey::SEAL . '%'],
            );
            foreach ($open as $hash) {
                $sealed[$table] += (int) $this->connection->update(
                    $table,
                    [$column => $this->key->seal((string) $hash)],
                    [$column => $hash],
                );
            }
        }

        return $sealed;
    }
}

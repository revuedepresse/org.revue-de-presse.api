<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Console;

use App\Newsletter\Infrastructure\Crypto\AddressHashKey;
use App\Newsletter\Infrastructure\Crypto\StaticEncryptionKey;
use App\Newsletter\Infrastructure\Doctrine\Type\EncryptedStringType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('newsletter:rotate-encryption-key', 'Re-encrypt every row using NEWSLETTER_ENCRYPTION_KEY_NEXT')]
final class RotateEncryptionKeyCommand extends Command
{
    private const STUDIO_ROWS = 'SELECT did, tiktok_access, tiktok_refresh FROM studio_account WHERE tiktok_refresh IS NOT NULL';
    private const ROWS = 'SELECT email_hash, edition, email_encrypted FROM newsletter_subscribers';

    public function __construct(
        private readonly Connection $connection,
        private readonly StaticEncryptionKey $key,
        private readonly AddressHashKey $hashKey,
    ) { parent::__construct(); }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $next = $this->key->next();
        if ($next === null) {
            $io->error('Set NEWSLETTER_ENCRYPTION_KEY_NEXT before running this command.');
            return 4;
        }

        try {
            $count = $this->connection->transactional(fn (): int => $this->reencrypt($next) + $this->reencryptStudio($next));
        } catch (\RuntimeException $e) {
            $io->error(sprintf('Nothing was changed: %s. Keep both keys as they are.', $e->getMessage()));
            return Command::FAILURE;
        }

        $io->success(sprintf('Re-encrypted %d rows, each read back with the next key alone. Now: move NEXT → primary in .env.local and unset NEXT.', $count));
        return Command::SUCCESS;
    }

    private function reencrypt(string $next): int
    {
        foreach ($this->connection->fetchAllAssociative(self::ROWS) as $row) {
            $raw = self::bytes($row['email_encrypted']);
            $address = EncryptedStringType::decrypt($raw, $this->key->primary()) ?? EncryptedStringType::decrypt($raw, $next);
            if ($address === null || !$this->hashKey->matches((string) $row['email_hash'], hash('sha256', $address))) {
                throw new \RuntimeException(sprintf('row %s (%s) does not open with either key', $row['email_hash'], $row['edition']));
            }

            $this->connection->update(
                'newsletter_subscribers',
                ['email_encrypted' => EncryptedStringType::encrypt($address, $next)],
                ['email_hash' => $row['email_hash'], 'edition' => $row['edition']],
                ['email_encrypted' => ParameterType::LARGE_OBJECT],
            );
        }

        $count = 0;
        foreach ($this->connection->fetchAllAssociative(self::ROWS) as $row) {
            $address = EncryptedStringType::decrypt(self::bytes($row['email_encrypted']), $next);
            if ($address === null || !$this->hashKey->matches((string) $row['email_hash'], hash('sha256', $address))) {
                throw new \RuntimeException(sprintf('row %s (%s) does not open with the next key', $row['email_hash'], $row['edition']));
            }
            $count++;
        }

        return $count;
    }

    private function reencryptStudio(string $next): int
    {
        $rows = $this->connection->fetchAllAssociative(self::STUDIO_ROWS);
        foreach ($rows as $row) {
            $sealed = [];
            foreach (['tiktok_access', 'tiktok_refresh'] as $column) {
                $raw = (string) base64_decode((string) $row[$column], true);
                $token = EncryptedStringType::decrypt($raw, $this->key->primary()) ?? EncryptedStringType::decrypt($raw, $next);
                if ($token === null) {
                    throw new \RuntimeException('a studio connection does not open with either key');
                }
                $sealed[$column] = base64_encode(EncryptedStringType::encrypt($token, $next));
            }
            $this->connection->update('studio_account', $sealed, ['did' => $row['did']]);
        }

        return count($rows);
    }

    private static function bytes(mixed $value): string
    {
        return is_resource($value) ? (string) stream_get_contents($value) : (string) $value;
    }
}

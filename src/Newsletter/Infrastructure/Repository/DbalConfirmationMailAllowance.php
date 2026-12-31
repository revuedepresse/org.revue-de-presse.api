<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Repository;

use App\Newsletter\Domain\Service\ConfirmationMailAllowance;
use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Domain\ValueObject\EmailAddress;
use App\Newsletter\Infrastructure\Crypto\AddressHashKey;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Ulid;

final class DbalConfirmationMailAllowance implements ConfirmationMailAllowance
{
    public const PER_DAY = 3;

    private const TABLE = 'newsletter_confirmation_mail';

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        private readonly AddressHashKey $hashKey,
    ) {}

    public function take(EmailAddress $email, Edition $edition): bool
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $since = $now->modify('-1 day')->format('Y-m-d H:i:sP');

        $this->connection->executeStatement(
            sprintf('DELETE FROM %s WHERE requested_at <= :since', self::TABLE),
            ['since' => $since],
        );

        // Written before it is counted, so concurrent requests see each other.
        $id = (string) new Ulid();
        $this->connection->insert(self::TABLE, [
            'id' => $id,
            'mailbox_hash' => $this->hashKey->seal($email->mailboxHash()),
            'edition' => $edition->value,
            'requested_at' => $now->format('Y-m-d H:i:sP'),
        ]);

        $taken = (int) $this->connection->fetchOne(
            sprintf('SELECT COUNT(*) FROM %s WHERE mailbox_hash IN (:mailbox) AND edition = :edition', self::TABLE),
            ['mailbox' => $this->hashKey->storedForms($email->mailboxHash()), 'edition' => $edition->value],
            ['mailbox' => ArrayParameterType::STRING],
        );

        if ($taken <= self::PER_DAY) {
            return true;
        }

        $this->connection->delete(self::TABLE, ['id' => $id]);

        return false;
    }
}

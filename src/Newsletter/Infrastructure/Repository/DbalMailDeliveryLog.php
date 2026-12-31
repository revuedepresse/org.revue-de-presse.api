<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Repository;

use App\Newsletter\Domain\Repository\MailDeliveryLog;
use App\Newsletter\Domain\ValueObject\MailDelivery;
use App\Newsletter\Infrastructure\Crypto\AddressHashKey;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes with the connection rather than the entity manager, deliberately.
 *
 * This runs from inside a transport event, which may fire in the middle of a
 * request that has its own unit of work open. Flushing someone else's pending
 * changes from here would be a surprising thing for a log to do.
 */
final class DbalMailDeliveryLog implements MailDeliveryLog
{
    private const TABLE = 'newsletter_mail_delivery';

    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly AddressHashKey $hashKey,
    ) {}

    public function record(MailDelivery $delivery): void
    {
        try {
            $this->connection->insert(self::TABLE, [
                'outcome' => $delivery->outcome->value,
                'purpose' => $delivery->purpose->value,
                'recipient_hash' => $this->hashKey->seal($delivery->recipientHash),
                'message_id' => $delivery->messageId,
                'remote_queue_id' => $delivery->remoteQueueId,
                'edition' => $delivery->edition,
                'error' => $delivery->error,
                'occurred_at' => $delivery->occurredAt->format('Y-m-d H:i:sP'),
            ]);
        } catch (Throwable $e) {
            // Never the reason a message fails to go out.
            $this->logger->error('could not record a mail delivery', [
                'outcome' => $delivery->outcome->value,
                'purpose' => $delivery->purpose->value,
                'error' => $e->getMessage(),
            ]);
        }
    }
}

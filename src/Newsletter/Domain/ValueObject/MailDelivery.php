<?php
declare(strict_types=1);

namespace App\Newsletter\Domain\ValueObject;

use DateTimeImmutable;

/**
 * One attempt to send one message.
 *
 * The recipient is kept as the same hash the subscriber table uses, never as
 * an address: this row joins to a subscriber, and a second, unencrypted copy
 * of everybody's address is exactly what the encryption there is for.
 */
final readonly class MailDelivery
{
    public function __construct(
        public MailOutcome $outcome,
        public MailPurpose $purpose,
        public string $recipientHash,
        public ?string $messageId,
        public ?string $remoteQueueId,
        public ?string $edition,
        public ?string $error,
        public DateTimeImmutable $occurredAt,
    ) {}
}

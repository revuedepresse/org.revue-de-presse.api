<?php
declare(strict_types=1);

namespace App\Newsletter\Domain\Repository;

use App\Newsletter\Domain\ValueObject\MailDelivery;

interface MailDeliveryLog
{
    /**
     * Records one attempt.
     *
     * Recording must never be the reason a message fails to go out, so an
     * implementation swallows its own errors rather than letting them reach
     * the caller: a lost row is a gap in a record, a thrown exception here
     * would be a subscriber who never hears from us.
     */
    public function record(MailDelivery $delivery): void;
}

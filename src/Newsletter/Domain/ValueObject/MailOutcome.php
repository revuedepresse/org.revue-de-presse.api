<?php
declare(strict_types=1);

namespace App\Newsletter\Domain\ValueObject;

/**
 * What became of one message, as far as this application can see.
 *
 * `Sent` means the receiving server accepted it, not that anybody read it: a
 * message accepted here can still bounce minutes later, and that bounce
 * arrives somewhere this application never looks. Treating `Sent` as delivery
 * is the mistake this type exists to make harder.
 */
enum MailOutcome: string
{
    case Sent = 'sent';
    case Failed = 'failed';
}

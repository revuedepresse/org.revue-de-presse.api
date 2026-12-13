<?php
declare(strict_types=1);

namespace App\Newsletter\Domain\ValueObject;

/**
 * Why a message was sent.
 *
 * Travels on the message itself, as a header, because the only place that
 * knows the reason is the code that builds the mail, while the only place
 * that knows the outcome is the transport. Nothing else joins the two.
 */
enum MailPurpose: string
{
    case Confirmation = 'confirmation';
    case DailyReport = 'daily-report';

    /** Mail the application sends without saying why. */
    case Unknown = 'unknown';

    public const HEADER = 'X-Rdp-Purpose';

    public static function fromHeader(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Unknown;
    }
}

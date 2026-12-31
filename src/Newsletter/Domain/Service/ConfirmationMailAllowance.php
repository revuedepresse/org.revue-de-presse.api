<?php
declare(strict_types=1);

namespace App\Newsletter\Domain\Service;

use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Domain\ValueObject\EmailAddress;

/** How many confirmation mails one mailbox may still be sent for one edition. */
interface ConfirmationMailAllowance
{
    /** Takes one mail out of the allowance; false when none is left. */
    public function take(EmailAddress $email, Edition $edition): bool;
}

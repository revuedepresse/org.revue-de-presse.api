<?php
declare(strict_types=1);

namespace App\Newsletter\Domain\Repository;

/** Another request stored this address and edition first. */
final class SubscriberAlreadyEnrolled extends \RuntimeException
{
}

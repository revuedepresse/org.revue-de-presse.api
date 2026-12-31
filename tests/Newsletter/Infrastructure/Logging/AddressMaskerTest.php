<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Logging;

use App\Newsletter\Infrastructure\Logging\AddressMasker;
use PHPUnit\Framework\TestCase;

final class AddressMaskerTest extends TestCase
{
    public function test_every_address_in_a_message_is_masked(): void
    {
        self::assertSame(
            '550 <a***@example.org>: unknown, b***@example.net',
            AddressMasker::mask('550 <alice+x@example.org>: unknown, bob@example.net'),
        );
    }
}

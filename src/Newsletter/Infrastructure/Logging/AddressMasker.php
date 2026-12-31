<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Logging;

final class AddressMasker
{
    /** The same form EmailAddress::__toString() gives: a***@example.org. */
    public static function mask(string $text): string
    {
        return preg_replace('/([^\s<>"\'@])[^\s<>"\'@]*@([^\s<>"\'@,;]+)/', '$1***@$2', $text) ?? '';
    }
}

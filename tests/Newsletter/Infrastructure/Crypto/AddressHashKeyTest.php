<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Crypto;

use App\Newsletter\Infrastructure\Crypto\AddressHashKey;
use PHPUnit\Framework\TestCase;

final class AddressHashKeyTest extends TestCase
{
    private string $hash;

    protected function setUp(): void
    {
        $this->hash = hash('sha256', 'alice@example.com');
    }

    public function test_a_sealed_hash_depends_on_the_key_and_fits_the_column(): void
    {
        $sealed = self::key('a')->seal($this->hash);

        self::assertSame(64, strlen($sealed));
        self::assertNotSame($this->hash, $sealed);
        self::assertSame($sealed, self::key('a')->seal($this->hash));
        self::assertNotSame($sealed, self::key('b')->seal($this->hash));
    }

    public function test_sealing_twice_changes_nothing(): void
    {
        $sealed = self::key('a')->seal($this->hash);

        self::assertSame($sealed, self::key('a')->seal($sealed));
    }

    public function test_a_row_is_recognised_in_either_form_and_no_other(): void
    {
        $key = self::key('a');

        self::assertTrue($key->matches($this->hash, $this->hash));
        self::assertTrue($key->matches($key->seal($this->hash), $this->hash));
        self::assertFalse($key->matches(self::key('b')->seal($this->hash), $this->hash));
    }

    public function test_without_a_key_hashes_are_kept_as_they_come(): void
    {
        foreach ([null, ''] as $unset) {
            $key = new AddressHashKey($unset);
            self::assertFalse($key->isSet());
            self::assertSame($this->hash, $key->seal($this->hash));
            self::assertSame([$this->hash], $key->storedForms($this->hash));
        }
    }

    public function test_a_short_key_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);

        new AddressHashKey(base64_encode('short'));
    }

    private static function key(string $byte): AddressHashKey
    {
        return new AddressHashKey(base64_encode(str_repeat($byte, 32)));
    }
}

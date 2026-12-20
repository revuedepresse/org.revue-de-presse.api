<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Domain\ValueObject;

use App\Newsletter\Domain\ValueObject\EmailAddress;
use App\Newsletter\Domain\ValueObject\InvalidEmailAddress;
use PHPUnit\Framework\TestCase;

final class EmailAddressTest extends TestCase
{
    public function test_normalises_to_lowercase_and_trims(): void
    {
        $email = EmailAddress::fromString('  Alice@Example.COM  ');
        self::assertSame('alice@example.com', $email->value());
    }

    public function test_hash_is_stable_sha256_of_normalised(): void
    {
        $email = EmailAddress::fromString('alice@example.com');
        self::assertSame(hash('sha256', 'alice@example.com'), $email->hash());
    }

    public function test_rejects_malformed_input(): void
    {
        $this->expectException(InvalidEmailAddress::class);
        EmailAddress::fromString('not-an-email');
    }

    public function test_rejects_empty_string(): void
    {
        $this->expectException(InvalidEmailAddress::class);
        EmailAddress::fromString('   ');
    }

    public function test_to_string_redacts_local_part(): void
    {
        $email = EmailAddress::fromString('alice@example.com');
        self::assertSame('a***@example.com', (string) $email);
    }

    public function test_unmask_returns_plain_value(): void
    {
        $email = EmailAddress::fromString('alice@example.com');
        self::assertSame('alice@example.com', $email->unmask());
    }

    public function test_knows_which_domains_can_never_receive_mail(): void
    {
        // Reserved by RFC 2606 and RFC 6761; example.com/.net/.org also
        // publish a null MX (RFC 7505).
        $reserved = [
            'test@example.com',
            'test@example.net',
            'test@example.org',
            'someone@mail.example.org',
            'someone@anything.test',
            'someone@anything.invalid',
            'someone@anything.example',
            'someone@host.localhost',
        ];

        foreach ($reserved as $address) {
            self::assertTrue(
                EmailAddress::fromString($address)->hasReservedDomain(),
                sprintf('%s should be recognised as undeliverable', $address),
            );
        }
    }

    public function test_leaves_deliverable_domains_alone(): void
    {
        $deliverable = [
            'alice@revue-de-presse.org',
            'alice@gmail.com',
            'alice@example.company',
            'alice@myexample.com',
            'alice@example.com.chosen-by-an-attacker.net',
            'alice@testing.fr',
            'alice@localhost.fr',
        ];

        foreach ($deliverable as $address) {
            self::assertFalse(
                EmailAddress::fromString($address)->hasReservedDomain(),
                sprintf('%s should be treated as a real address', $address),
            );
        }
    }
}

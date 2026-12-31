<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Console;

use App\Newsletter\Infrastructure\Console\RotateEncryptionKeyCommand;
use App\Newsletter\Infrastructure\Crypto\AddressHashKey;
use App\Newsletter\Infrastructure\Crypto\StaticEncryptionKey;
use App\Newsletter\Infrastructure\Doctrine\Type\EncryptedStringType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class RotateEncryptionKeyCommandTest extends TestCase
{
    private Connection $db;
    private string $old;
    private string $new;

    protected function setUp(): void
    {
        $this->old = base64_encode(random_bytes(32));
        $this->new = base64_encode(random_bytes(32));
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE newsletter_subscribers (email_hash TEXT, edition TEXT, email_encrypted BLOB)');
    }

    public function test_every_address_opens_with_the_next_key_alone(): void
    {
        $this->store('alice@example.com', $this->old);
        $this->store('bob@example.com', $this->new);

        $tester = $this->rotate($this->new);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['alice@example.com', 'bob@example.com'], $this->readWith($this->new));
        self::assertSame([null, null], $this->readWith($this->old));
    }

    public function test_one_unreadable_row_changes_nothing(): void
    {
        $this->store('alice@example.com', $this->old);
        $this->store('bob@example.com', base64_encode(random_bytes(32)));

        self::assertSame(1, $this->rotate($this->new)->getStatusCode());
        self::assertSame(['alice@example.com', null], $this->readWith($this->old));
    }

    public function test_it_needs_a_next_key(): void
    {
        self::assertSame(4, $this->rotate(null)->getStatusCode());
    }

    public function test_a_sealed_row_is_rotated_and_one_sealed_with_another_key_is_refused(): void
    {
        $this->store('alice@example.com', $this->old);
        $seal = fn (AddressHashKey $key): int => (int) $this->db->executeStatement(
            'UPDATE newsletter_subscribers SET email_hash = ?',
            [$key->seal(hash('sha256', 'alice@example.com'))],
        );

        $seal(new AddressHashKey(base64_encode(random_bytes(32))));
        self::assertSame(1, $this->rotate($this->new)->getStatusCode());

        $seal($this->hashKey());
        self::assertSame(0, $this->rotate($this->new)->getStatusCode());
    }

    private function hashKey(): AddressHashKey
    {
        return new AddressHashKey(base64_encode(str_repeat('a', 32)));
    }

    private function rotate(?string $next): CommandTester
    {
        $tester = new CommandTester(new RotateEncryptionKeyCommand($this->db, new StaticEncryptionKey($this->old, $next), $this->hashKey()));
        $tester->execute([]);

        return $tester;
    }

    private function store(string $address, string $key): void
    {
        $this->db->insert('newsletter_subscribers', [
            'email_hash' => hash('sha256', $address),
            'edition' => 'fr',
            'email_encrypted' => EncryptedStringType::encrypt($address, (new StaticEncryptionKey($key))->primary()),
        ]);
    }

    /** @return list<?string> */
    private function readWith(string $key): array
    {
        return array_map(
            static fn (mixed $raw): ?string => EncryptedStringType::decrypt((string) $raw, (new StaticEncryptionKey($key))->primary()),
            $this->db->fetchFirstColumn('SELECT email_encrypted FROM newsletter_subscribers ORDER BY rowid'),
        );
    }
}

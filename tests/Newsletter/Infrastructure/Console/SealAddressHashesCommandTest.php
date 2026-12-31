<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Console;

use App\Newsletter\Infrastructure\Console\SealAddressHashesCommand;
use App\Newsletter\Infrastructure\Crypto\AddressHashKey;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SealAddressHashesCommandTest extends TestCase
{
    private const COLUMNS = [
        'newsletter_subscribers' => 'email_hash',
        'newsletter_mail_delivery' => 'recipient_hash',
        'newsletter_confirmation_mail' => 'mailbox_hash',
    ];

    private Connection $db;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (self::COLUMNS as $table => $column) {
            $this->db->executeStatement(sprintf('CREATE TABLE %s (%s TEXT, edition TEXT)', $table, $column));
            foreach (['fr', 'us'] as $edition) {
                $this->db->insert($table, [$column => hash('sha256', 'alice@example.com'), 'edition' => $edition]);
            }
        }
    }

    public function test_every_stored_hash_is_sealed_and_a_second_run_changes_nothing(): void
    {
        $key = new AddressHashKey(base64_encode(str_repeat('a', 32)));
        $sealed = $key->seal(hash('sha256', 'alice@example.com'));

        foreach ([2, 0] as $changed) {
            $tester = new CommandTester(new SealAddressHashesCommand($this->db, $key));
            self::assertSame(0, $tester->execute([]));
            foreach (self::COLUMNS as $table => $column) {
                self::assertStringContainsString(sprintf('%s: %d row(s) sealed', $table, $changed), $tester->getDisplay());
                self::assertSame([$sealed, $sealed], $this->db->fetchFirstColumn(sprintf('SELECT %s FROM %s', $column, $table)));
            }
        }
    }

    public function test_it_needs_a_key(): void
    {
        self::assertSame(2, (new CommandTester(new SealAddressHashesCommand($this->db, new AddressHashKey())))->execute([]));
    }
}

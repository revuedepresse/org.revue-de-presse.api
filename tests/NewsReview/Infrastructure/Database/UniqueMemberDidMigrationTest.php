<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Database;

use App\NewsReview\Infrastructure\Database\Migrations\Version20261025200000;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class UniqueMemberDidMigrationTest extends TestCase
{
    public function test_postgresql_builds_the_index_without_blocking_writes(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'serverVersion' => '14']);
        $migration = new Version20261025200000($connection, new NullLogger());

        self::assertFalse($migration->isTransactional(), 'CREATE INDEX CONCURRENTLY cannot run in a transaction');

        $migration->up(new Schema());
        $sql = array_map(static fn($query): string => (string) $query->getStatement(), $migration->getSql());

        self::assertSame(
            ["CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS uniq_weaving_user_did ON weaving_user (usr_twitter_id) WHERE usr_twitter_id LIKE 'did:%'"],
            $sql,
        );
    }

    public function test_a_did_is_recorded_once_whatever_its_handle_and_twitter_ids_stay_free(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE weaving_user (usr_id INTEGER NOT NULL, usr_twitter_id VARCHAR(255), usr_twitter_username VARCHAR(255))');
        $connection->executeStatement("INSERT INTO weaving_user VALUES (1, 'did:plc:a', 'reporterre.bsky.social'), (2, '42', 'old'), (3, '42', 'older')");

        $this->run_($connection, 'up');

        try {
            $connection->executeStatement("INSERT INTO weaving_user VALUES (4, 'did:plc:a', 'reporterre.net')");
            self::fail('a second record for one DID must be rejected');
        } catch (\Doctrine\DBAL\Exception $expected) {
        }
        $connection->executeStatement("INSERT INTO weaving_user VALUES (5, '42', 'oldest')");

        $this->run_($connection, 'down');

        $connection->executeStatement("INSERT INTO weaving_user VALUES (6, 'did:plc:a', 'reporterre.net')");
        self::assertSame(2, (int) $connection->fetchOne("SELECT count(*) FROM weaving_user WHERE usr_twitter_id = 'did:plc:a'"));
    }

    private function run_(Connection $connection, string $direction): void
    {
        $migration = new Version20261025200000($connection, new NullLogger());
        $migration->{$direction}(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement((string) $query->getStatement());
        }
    }
}

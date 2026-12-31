<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Database;

use App\NewsReview\Infrastructure\Database\Migrations\Version20261228140000;
use App\NewsReview\Infrastructure\Database\Migrations\Version20261229120000;
use App\NewsReview\Infrastructure\Database\Migrations\Version20261231150100;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;

/**
 * social_account on SQLite, built from the migrations' own statements. SQLite
 * cannot re-key a table, so the old key is left out and the new one stands as a
 * unique index over the columns the migration names. NOW() is supplied;
 * CAST(... AS JSONB) runs but does not keep the document, so no evidence here.
 */
trait SocialAccountSqlite
{
    private function socialAccountDatabase(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'sqlite3', 'memory' => true]);
        $connection->executeStatement("ATTACH DATABASE ':memory:' AS public");
        $native = $connection->getNativeConnection();
        if (!$native instanceof \SQLite3) {
            throw new \LogicException('the sqlite3 driver is expected to expose an SQLite3 handle');
        }
        $native->createFunction('NOW', static fn (): string => '2026-12-29 12:00:00', 0);

        $create = str_replace(
            ['DEFAULT NOW()', "    PRIMARY KEY (publisher_handle),\n"],
            ['DEFAULT CURRENT_TIMESTAMP', ''],
            $this->migrationSql(Version20261228140000::class)[0],
        );
        $connection->executeStatement($create);

        $rekeying = $this->migrationSql(Version20261229120000::class);
        $connection->executeStatement($rekeying[0]);
        $connection->executeStatement($rekeying[1]);
        $connection->executeStatement($this->migrationSql(Version20261231150100::class)[0]);

        $connection->executeStatement('CREATE TABLE weaving_user (usr_twitter_username TEXT)');
        $connection->executeStatement("INSERT INTO weaving_user VALUES ('one.example'), ('two.example')");

        preg_match('/PRIMARY KEY \(([^)]+)\)/', implode("\n", $rekeying), $key);
        $connection->executeStatement(sprintf('CREATE UNIQUE INDEX public.social_account_pkey ON social_account (%s)', $key[1]));

        return $connection;
    }

    /**
     * @return list<string>
     */
    private function migrationSql(string $version): array
    {
        $migration = new $version(
            DriverManager::getConnection(['driver' => 'pdo_pgsql', 'serverVersion' => '14']),
            new NullLogger(),
        );
        $migration->up(new Schema());

        return array_map(static fn ($query): string => (string) $query->getStatement(), $migration->getSql());
    }
}

<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Database;

use App\NewsReview\Infrastructure\Database\Migrations\Version20261228140000;
use App\NewsReview\Infrastructure\Database\Migrations\Version20261229120000;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SocialAccountSchemaTest extends TestCase
{
    public function test_the_table_is_keyed_by_platform_and_publisher_handle(): void
    {
        self::assertSame([
            'ALTER TABLE public.tiktok_account RENAME TO social_account',
            "ALTER TABLE public.social_account ADD COLUMN platform TEXT NOT NULL DEFAULT 'tiktok'",
            'ALTER TABLE public.social_account DROP CONSTRAINT tiktok_account_pkey',
            'ALTER TABLE public.social_account ADD CONSTRAINT social_account_pkey PRIMARY KEY (platform, publisher_handle)',
            'ALTER TABLE public.social_account RENAME CONSTRAINT tiktok_account_official_is_grounded TO social_account_official_is_grounded',
            "COMMENT ON TABLE public.social_account IS\n    'Accounts vetted for mention in a published caption, keyed by platform and by the publisher handle the rankings use'",
            "COMMENT ON COLUMN public.social_account.platform IS\n    'The platform the account is held on'",
        ], $this->postgresql('up'));
    }

    public function test_the_existing_rows_are_carried_over_as_tiktok(): void
    {
        $connection = $this->tableBeforeTheMigration();
        $connection->executeStatement("INSERT INTO public.tiktok_account (publisher_handle, username, official) VALUES ('one.example', 'one', FALSE)");
        $connection->executeStatement("INSERT INTO public.tiktok_account (publisher_handle) VALUES ('two.example')");

        $this->renameAndAddPlatform($connection);

        self::assertSame(
            [
                ['platform' => 'tiktok', 'publisher_handle' => 'one.example', 'username' => 'one'],
                ['platform' => 'tiktok', 'publisher_handle' => 'two.example', 'username' => null],
            ],
            $connection->fetchAllAssociative('SELECT platform, publisher_handle, username FROM public.social_account ORDER BY publisher_handle'),
        );
    }

    public function test_no_unique_constraint_stands_on_username(): void
    {
        foreach ([...$this->postgresql('up', Version20261228140000::class), ...$this->postgresql('up')] as $statement) {
            self::assertDoesNotMatchRegularExpression('/\bUNIQUE\b|PRIMARY KEY \([^)]*username/i', $statement);
        }

        $connection = $this->tableBeforeTheMigration();
        $this->renameAndAddPlatform($connection);
        $connection->executeStatement("INSERT INTO public.social_account (publisher_handle, username) VALUES ('one.example', 'shared')");
        $connection->executeStatement("INSERT INTO public.social_account (publisher_handle, username) VALUES ('two.example', 'shared')");

        self::assertSame(2, (int) $connection->fetchOne("SELECT COUNT(*) FROM public.social_account WHERE username = 'shared'"));
    }

    public function test_an_official_row_still_carries_its_grounds(): void
    {
        $sql = $this->postgresql('up');

        self::assertContains(
            'ALTER TABLE public.social_account RENAME CONSTRAINT tiktok_account_official_is_grounded TO social_account_official_is_grounded',
            $sql,
        );
        self::assertSame([], preg_grep('/DROP CONSTRAINT .*official_is_grounded/', $sql));

        $connection = $this->tableBeforeTheMigration();
        $this->renameAndAddPlatform($connection);

        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->expectExceptionMessage('CHECK constraint failed');
        $connection->executeStatement("INSERT INTO public.social_account (publisher_handle, username, official) VALUES ('one.example', 'one', TRUE)");
    }

    public function test_down_returns_to_the_single_key_table_holding_tiktok_rows_only(): void
    {
        self::assertSame([
            "DELETE FROM public.social_account WHERE platform <> 'tiktok'",
            'ALTER TABLE public.social_account DROP CONSTRAINT social_account_pkey',
            'ALTER TABLE public.social_account DROP COLUMN platform',
            'ALTER TABLE public.social_account ADD CONSTRAINT tiktok_account_pkey PRIMARY KEY (publisher_handle)',
            'ALTER TABLE public.social_account RENAME CONSTRAINT social_account_official_is_grounded TO tiktok_account_official_is_grounded',
            'ALTER TABLE public.social_account RENAME TO tiktok_account',
            "COMMENT ON TABLE public.tiktok_account IS\n    'Accounts vetted for mention in a published caption, keyed by the publisher handle the rankings use'",
        ], $this->postgresql('down'));
    }

    /**
     * @param class-string<AbstractMigration> $version
     * @return list<string>
     */
    private function postgresql(string $direction, string $version = Version20261229120000::class): array
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'serverVersion' => '14']);
        $migration = new $version($connection, new NullLogger());
        $migration->{$direction}(new Schema());

        return array_map(static fn($query): string => (string) $query->getStatement(), $migration->getSql());
    }

    private function tableBeforeTheMigration(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement("ATTACH DATABASE ':memory:' AS public");
        $create = $this->postgresql('up', Version20261228140000::class)[0];
        $connection->executeStatement(str_replace('DEFAULT NOW()', 'DEFAULT CURRENT_TIMESTAMP', $create));

        return $connection;
    }

    // SQLite cannot alter constraints, so only the rename and the new column run here.
    private function renameAndAddPlatform(Connection $connection): void
    {
        foreach (array_slice($this->postgresql('up'), 0, 2) as $statement) {
            $connection->executeStatement($statement);
        }
    }
}

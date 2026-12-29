<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Database;

use App\NewsReview\Infrastructure\Database\Migrations\Version20261229160000;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class OutletAvatarMigrationTest extends TestCase
{
    public function test_postgresql_gives_an_outlet_somewhere_to_keep_its_current_avatar(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'serverVersion' => '14']);
        $migration = new Version20261229160000($connection, new NullLogger());

        $migration->up(new Schema());
        $sql = array_map(static fn($query): string => (string) $query->getStatement(), $migration->getSql());

        self::assertSame(
            ['ALTER TABLE weaving_user ADD COLUMN IF NOT EXISTS usr_avatar_url TEXT DEFAULT NULL'],
            $sql,
            'adding a nullable column with no default rewrites no row, so it does not block writes',
        );
    }

    public function test_postgresql_down_removes_what_up_added(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'serverVersion' => '14']);
        $migration = new Version20261229160000($connection, new NullLogger());

        $migration->down(new Schema());
        $sql = array_map(static fn($query): string => (string) $query->getStatement(), $migration->getSql());

        self::assertSame(['ALTER TABLE weaving_user DROP COLUMN IF EXISTS usr_avatar_url'], $sql);
    }
}

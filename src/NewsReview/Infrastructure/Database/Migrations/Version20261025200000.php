<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * usr_twitter_id holds a Bluesky account's DID, or a numeric Twitter id, which
 * stays unconstrained. Fails while a DID is recorded twice.
 */
final class Version20261025200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow one weaving_user record per Bluesky DID (usr_twitter_id)';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $concurrently = $this->isPostgreSql() ? 'CONCURRENTLY ' : '';
        $this->addSql(sprintf(
            "CREATE UNIQUE INDEX %sIF NOT EXISTS uniq_weaving_user_did ON weaving_user (usr_twitter_id) WHERE usr_twitter_id LIKE 'did:%%'",
            $concurrently,
        ));
    }

    public function down(Schema $schema): void
    {
        $concurrently = $this->isPostgreSql() ? 'CONCURRENTLY ' : '';
        $this->addSql(sprintf('DROP INDEX %sIF EXISTS uniq_weaving_user_did', $concurrently));
    }

    private function isPostgreSql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }
}

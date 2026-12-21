<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The index the live day's ranking reads through.
 *
 * Ranking a day in progress asks for the most recent fetched measurement of
 * each of that day's posts. Every index on status_popularity leads with
 * publication_id or status_id and none mentions measured_by or checked_at
 * alone, so that question was answered by reading every measurement of every
 * candidate post and discarding all but the last: the table holds some 14
 * measurements per post.
 */
final class Version20261221210000 extends AbstractMigration
{
    private const INDEX = 'idx_status_popularity_fetch_latest';

    public function getDescription(): string
    {
        return 'Index the latest fetched measurement per publication, so the day in progress can be ranked without reading every measurement';
    }

    /**
     * CREATE INDEX CONCURRENTLY cannot run inside a transaction, and this table
     * is large enough that building the index under a write lock is not an
     * option.
     */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if (!$this->isPostgreSql()) {
            $this->addSql(sprintf(
                'CREATE INDEX IF NOT EXISTS %s ON status_popularity (publication_id, checked_at DESC)',
                self::INDEX,
            ));

            return;
        }

        // A concurrent build that fails leaves the index behind and marked
        // invalid; the planner ignores it, and because this migration is only
        // recorded on success it will be attempted again. CREATE INDEX ... IF
        // NOT EXISTS would then find the invalid one and do nothing at all, so
        // the wreckage of an earlier attempt is cleared first. Dropping it is
        // allowed inside a transaction, which is why only this part may be.
        $this->addSql(sprintf(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1
                 FROM pg_class c
                 JOIN pg_index i ON i.indexrelid = c.oid
                WHERE c.relname = '%s'
                  AND NOT i.indisvalid) THEN
        EXECUTE 'DROP INDEX %s';
    END IF;
END
$$;
SQL,
            self::INDEX,
            self::INDEX,
        ));

        // Partial, because only fetched measurements are collected through the
        // day; first-sighting rows are one per post and already cheap to find.
        // Descending on checked_at so the latest measurement of a post is the
        // first row read rather than the last.
        $this->addSql(sprintf(
            'CREATE INDEX CONCURRENTLY IF NOT EXISTS %s ON public.status_popularity (publication_id, checked_at DESC) WHERE measured_by = %s',
            self::INDEX,
            "'fetch'",
        ));
    }

    public function down(Schema $schema): void
    {
        $this->addSql(sprintf(
            'DROP INDEX %s IF EXISTS %s',
            $this->isPostgreSql() ? 'CONCURRENTLY' : '',
            self::INDEX,
        ));
    }

    private function isPostgreSql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }
}

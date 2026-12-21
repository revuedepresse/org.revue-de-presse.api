<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221230000 extends AbstractMigration
{
    private const TABLE = 'ranking_frame';

    public function getDescription(): string
    {
        return 'Record each change to a list ranking, so any past moment can be replayed and any publication trajectory drawn';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<SQL
CREATE TABLE IF NOT EXISTS public.ranking_frame (
    list           VARCHAR(32) NOT NULL,
    ranking        VARCHAR(32) NOT NULL,
    snapshot_at    TIMESTAMP(0) WITH TIME ZONE NOT NULL,
    place          SMALLINT NOT NULL,
    publication_id VARCHAR(36) NOT NULL,
    reposts        INT NOT NULL,
    likes          INT NOT NULL,
    day            DATE NOT NULL,
    source         VARCHAR(8) NOT NULL DEFAULT 'served'
                   CONSTRAINT chk_ranking_frame_source CHECK (source IN ('served', 'rebuilt')),
    PRIMARY KEY (list, ranking, snapshot_at, place)
)
SQL);

        $this->addSql(sprintf(
            'CREATE INDEX IF NOT EXISTS idx_%s_trajectory ON public.%s (list, ranking, publication_id, snapshot_at)',
            self::TABLE,
            self::TABLE,
        ));
    }

    public function down(Schema $schema): void
    {
        $this->addSql(sprintf('DROP TABLE IF EXISTS public.%s', self::TABLE));
    }
}

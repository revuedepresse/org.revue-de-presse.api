<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228140000 extends AbstractMigration
{
    private const TABLE = 'tiktok_account';

    public function getDescription(): string
    {
        return 'Hold which social account belongs to a publisher, with the grounds for saying so, so a caption names no account the publisher has not claimed';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<SQL
CREATE TABLE IF NOT EXISTS public.tiktok_account (
    publisher_handle TEXT NOT NULL,
    username         TEXT,
    official         BOOLEAN NOT NULL DEFAULT FALSE,
    evidence_url     TEXT,
    reason           TEXT,
    judged_by        TEXT,
    judged_at        TIMESTAMP WITH TIME ZONE,
    last_posted_on   DATE,
    evidence         JSONB,
    gathered_at      TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW(),
    PRIMARY KEY (publisher_handle),
    CONSTRAINT tiktok_account_official_is_grounded
        CHECK (NOT official OR (username IS NOT NULL AND evidence_url IS NOT NULL AND judged_at IS NOT NULL))
)
SQL);

        $this->addSql(<<<SQL
COMMENT ON TABLE public.tiktok_account IS
    'Accounts vetted for mention in a published caption, keyed by the publisher handle the rankings use'
SQL);

        $this->addSql(<<<SQL
COMMENT ON COLUMN public.tiktok_account.official IS
    'Whether the account was judged to be the publisher''s own'
SQL);

        $this->addSql(<<<SQL
COMMENT ON COLUMN public.tiktok_account.evidence_url IS
    'The publisher''s own page that declares the account'
SQL);

        $this->addSql(<<<SQL
COMMENT ON COLUMN public.tiktok_account.evidence IS
    'The bundle the judgement was made from, kept so a verdict can be re-read'
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(sprintf('DROP TABLE IF EXISTS public.%s', self::TABLE));
    }
}

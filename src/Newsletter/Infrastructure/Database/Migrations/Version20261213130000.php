<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Newsletter: record what became of every message we hand to the mail server';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS newsletter_mail_delivery (
                id              BIGSERIAL PRIMARY KEY,
                outcome         VARCHAR(16) NOT NULL,
                purpose         VARCHAR(32) NOT NULL,
                recipient_hash  CHAR(64) NOT NULL,
                message_id      VARCHAR(255) NULL,
                remote_queue_id VARCHAR(255) NULL,
                edition         VARCHAR(16) NULL,
                error           VARCHAR(500) NULL,
                occurred_at     TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                CONSTRAINT chk_newsletter_mail_delivery_outcome CHECK (outcome IN ('sent','failed'))
            )
        SQL);

        // "What happened to this subscriber's mail?" is the question this
        // table exists to answer, so the recipient leads the index.
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_newsletter_mail_delivery_recipient ON newsletter_mail_delivery (recipient_hash, occurred_at DESC)');

        // "Is anything failing right now?" is the other one.
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_newsletter_mail_delivery_outcome ON newsletter_mail_delivery (outcome, occurred_at DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS newsletter_mail_delivery');
    }
}

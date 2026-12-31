<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Newsletter: count confirmation mails per mailbox and edition, and record every edition a mail was for';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE newsletter_confirmation_mail (
    id CHAR(26) NOT NULL PRIMARY KEY,
    mailbox_hash CHAR(64) NOT NULL,
    edition VARCHAR(16) NOT NULL,
    requested_at TIMESTAMP(0) WITH TIME ZONE NOT NULL
)
SQL);
        $this->addSql('CREATE INDEX idx_newsletter_confirmation_mail_mailbox ON newsletter_confirmation_mail (mailbox_hash, edition)');
        $this->addSql('CREATE INDEX idx_newsletter_confirmation_mail_requested_at ON newsletter_confirmation_mail (requested_at)');
        $this->addSql('ALTER TABLE newsletter_mail_delivery ALTER COLUMN edition TYPE VARCHAR(255)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE newsletter_mail_delivery ALTER COLUMN edition TYPE VARCHAR(16) USING LEFT(edition, 16)');
        $this->addSql('DROP TABLE newsletter_confirmation_mail');
    }
}

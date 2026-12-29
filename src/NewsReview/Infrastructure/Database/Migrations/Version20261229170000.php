<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Removes the avatar column added a migration ago, because the table already
 * had one.
 *
 * `weaving_user.usr_avatar` has been there all along: the collector writes it
 * when it first records an outlet and reads it back whenever it reads the
 * outlet. Adding `usr_avatar_url` beside it made two columns of one meaning,
 * with the collector filling one and the news review reading the other — so
 * the read would have stayed empty however often the collector ran.
 *
 * Dropped IF EXISTS, so this applies whether or not the column reached a given
 * database: nothing read it and nothing wrote it, so no row loses a value that
 * was ever served.
 */
final class Version20261229170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the duplicate avatar column; the outlet table already had usr_avatar';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE weaving_user DROP COLUMN IF EXISTS usr_avatar_url');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE weaving_user ADD COLUMN IF NOT EXISTS usr_avatar_url TEXT DEFAULT NULL');
    }
}

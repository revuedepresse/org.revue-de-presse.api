<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Gives an outlet one place to keep the address of its current avatar.
 *
 * Until now the only copy was the one written onto each publication as it was
 * collected. That address is content-addressed by the picture it names, so an
 * outlet that changes its avatar strands every address recorded before the
 * change: the pictures behind them are collected upstream and answer 404 for
 * good. A copy per publication therefore cannot be refreshed — there is one
 * for every post an outlet has ever made, each naming a different moment.
 *
 * One copy per outlet can be. Nothing reads this column until something fills
 * it, and a row that holds nothing leaves the reader on the publication's own
 * copy, so this migration changes no page on its own.
 *
 * The column is nullable with no default, which rewrites no row and takes no
 * long lock, so it is safe to add to a large table while it is being written.
 */
final class Version20261229160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Give an outlet one place to keep its current avatar, refreshable for its whole history';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE weaving_user ADD COLUMN IF NOT EXISTS usr_avatar_url TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE weaving_user DROP COLUMN IF EXISTS usr_avatar_url');
    }
}

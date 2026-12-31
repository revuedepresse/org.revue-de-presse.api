<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231150100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Vetted accounts: keep which member recorded a verdict';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.social_account ADD COLUMN recorded_by INTEGER DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.social_account DROP COLUMN recorded_by');
    }
}

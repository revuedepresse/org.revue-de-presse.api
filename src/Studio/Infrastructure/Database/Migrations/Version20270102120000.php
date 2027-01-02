<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Database\Migrations;

use App\Studio\Infrastructure\Database\StudioSchema;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the accounts, sessions, videos and posts of the open studio';
    }

    public function up(Schema $schema): void
    {
        foreach (StudioSchema::CREATED as $statement) {
            $this->addSql($statement);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['studio_publication', 'studio_render', 'studio_session', 'studio_account'] as $table) {
            $this->addSql('DROP TABLE ' . $table);
        }
    }
}

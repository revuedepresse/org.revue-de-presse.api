<?php

declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep a sketch of each picture shown, drawn while the picture arrives';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE IF NOT EXISTS picture_sketch (
    address  VARCHAR(512) NOT NULL PRIMARY KEY,
    code     VARCHAR(260) NOT NULL,
    drawn_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
)
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS picture_sketch');
    }
}

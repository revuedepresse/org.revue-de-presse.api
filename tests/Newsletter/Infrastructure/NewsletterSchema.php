<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure;

use App\Newsletter\Domain\Entity\Subscriber;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

/** The tables a sign-up writes to, in the in-memory database of a test. */
final class NewsletterSchema
{
    public static function create(EntityManagerInterface $em): void
    {
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema([$em->getClassMetadata(Subscriber::class)]);
        $em->getConnection()->executeStatement('DROP TABLE IF EXISTS newsletter_confirmation_mail');
        $em->getConnection()->executeStatement('CREATE TABLE newsletter_confirmation_mail (id CHAR(26) PRIMARY KEY, mailbox_hash CHAR(64) NOT NULL, edition VARCHAR(16) NOT NULL, requested_at TEXT NOT NULL)');
    }
}

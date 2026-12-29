<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Publication;

use App\NewsReview\Infrastructure\Publication\DbalLinkCards;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class DbalLinkCardsTest extends TestCase
{
    private const CARD = 't(embed,t(external,t(title,"Un titre",<,t(description,[],-,t,t),t(uri,"https://www.altereco.media/izo",-,t,t)),<,t(\'$type\',"app.bsky.embed.external#view",-,t,t),t),-,t,t)';
    private const IMAGES = 't(embed,t(images,[],<,t(\'$type\',"app.bsky.embed.images#view",-,t,t),t),-,t,t)';

    private Connection $db;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE publication (id INTEGER PRIMARY KEY, document_id VARCHAR(255), document TEXT)');
        $this->db->executeStatement(
            'INSERT INTO publication VALUES (1, ?, ?), (2, ?, ?)',
            ['at://card', base64_encode(self::CARD), 'at://images', base64_encode(self::IMAGES)],
        );
    }

    public function test_it_answers_with_the_card_of_each_post_that_has_one(): void
    {
        $cards = (new DbalLinkCards($this->db))->of(['at://card', 'at://images']);

        self::assertSame(['at://card'], array_keys($cards));
        self::assertSame('https://www.altereco.media/izo', $cards['at://card']->url);
        self::assertSame('Un titre', $cards['at://card']->title);
    }

    public function test_it_asks_nothing_of_the_database_for_no_posts(): void
    {
        self::assertSame([], (new DbalLinkCards($this->db))->of([]));
    }

    public function test_a_post_it_has_never_seen_simply_has_no_card(): void
    {
        self::assertSame([], (new DbalLinkCards($this->db))->of(['at://unknown']));
    }

    /**
     * Rows predating the base64 encoding hold the term as it stands.
     */
    public function test_it_reads_a_record_that_was_stored_unencoded(): void
    {
        $this->db->executeStatement('INSERT INTO publication VALUES (3, ?, ?)', ['at://plain', self::CARD]);

        $cards = (new DbalLinkCards($this->db))->of(['at://plain']);

        self::assertSame('https://www.altereco.media/izo', $cards['at://plain']->url);
    }
}

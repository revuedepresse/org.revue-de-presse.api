<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Database;

use App\NewsReview\Infrastructure\Database\Migrations\Version20270101090000;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RenamedOutletsMigrationTest extends TestCase
{
    private const DID = 'did:plc:6b66t3n65h3v2rdz3yjoombc';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'sqlite3', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE weaving_user (usr_twitter_id TEXT, usr_twitter_username TEXT, usr_user_name TEXT, usr_username_canonical TEXT, url TEXT, usr_full_name TEXT, usr_avatar TEXT)');
        $this->connection->executeStatement('CREATE TABLE social_account (platform TEXT, publisher_handle TEXT, reason TEXT, PRIMARY KEY (platform, publisher_handle))');
        $this->member(self::DID, 'lvslmedia.bsky.social', '"Le Vent Se Lève"', null);
        $this->member('did:plc:other', 'other.example', '"Other"', 'https://avatars.example/other');
        $this->vetted('tiktok', 'lvslmedia.bsky.social', 'kept');
        $this->vetted('threads', 'lvslmedia.bsky.social', 'kept');
        $this->vetted('tiktok', 'other.example', 'kept');
    }

    public function test_an_outlet_and_its_vetted_accounts_move_to_the_present_handle(): void
    {
        $other = $this->memberRow('did:plc:other');

        $this->migrate('up');

        $row = $this->memberRow(self::DID);
        foreach (['usr_twitter_username', 'usr_user_name', 'usr_username_canonical', 'url'] as $column) {
            self::assertSame('integrale.fr', $row[$column], $column);
        }
        self::assertSame('"L\'Intégrale"', base64_decode((string) $row['usr_full_name'], true));
        self::assertStringContainsString(self::DID, (string) $row['usr_avatar']);
        self::assertSame(['integrale.fr threads kept', 'integrale.fr tiktok kept', 'other.example tiktok kept'], $this->vettedRows());
        self::assertSame($other, $this->memberRow('did:plc:other'));
    }

    public function test_an_avatar_and_a_verdict_already_held_are_left_alone(): void
    {
        $this->connection->executeStatement("UPDATE weaving_user SET usr_avatar = 'https://avatars.example/newer' WHERE usr_twitter_id = :did", ['did' => self::DID]);
        $this->vetted('tiktok', 'integrale.fr', 'newer');

        $this->migrate('up');

        self::assertSame('https://avatars.example/newer', $this->memberRow(self::DID)['usr_avatar']);
        self::assertSame(
            ['integrale.fr threads kept', 'integrale.fr tiktok newer', 'lvslmedia.bsky.social tiktok kept', 'other.example tiktok kept'],
            $this->vettedRows(),
        );
    }

    public function test_down_gives_the_former_handle_back(): void
    {
        $before = $this->memberRow(self::DID);
        $vetted = $this->vettedRows();

        $this->migrate('up');
        $this->migrate('down');

        $after = $this->memberRow(self::DID);
        unset($before['usr_avatar'], $after['usr_avatar']);
        self::assertSame($before, $after);
        self::assertSame($vetted, $this->vettedRows());
    }

    private function migrate(string $direction): void
    {
        $migration = new Version20270101090000($this->connection, new NullLogger());
        $direction === 'up' ? $migration->up(new Schema()) : $migration->down(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    private function member(string $did, string $handle, string $name, ?string $avatar): void
    {
        $this->connection->insert('weaving_user', [
            'usr_twitter_id' => $did,
            'usr_twitter_username' => $handle,
            'usr_user_name' => $handle,
            'usr_username_canonical' => $handle,
            'url' => $handle,
            'usr_full_name' => base64_encode($name),
            'usr_avatar' => $avatar,
        ]);
    }

    private function vetted(string $platform, string $handle, string $reason): void
    {
        $this->connection->insert('social_account', ['platform' => $platform, 'publisher_handle' => $handle, 'reason' => $reason]);
    }

    /** @return array<string, mixed> */
    private function memberRow(string $did): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM weaving_user WHERE usr_twitter_id = :did', ['did' => $did])[0];
    }

    /** @return list<mixed> */
    private function vettedRows(): array
    {
        return $this->connection->fetchFirstColumn("SELECT publisher_handle || ' ' || platform || ' ' || reason FROM social_account ORDER BY 1");
    }
}

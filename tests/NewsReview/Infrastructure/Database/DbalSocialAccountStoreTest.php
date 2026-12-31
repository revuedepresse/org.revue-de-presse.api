<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Database;

use App\NewsReview\Domain\Publisher\AccountVerdict;
use App\NewsReview\Domain\Publisher\VettedAccountDto;
use App\NewsReview\Infrastructure\Database\DbalVettedAccountStore;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class DbalSocialAccountStoreTest extends TestCase
{
    use SocialAccountSqlite;

    private Connection $connection;
    private DbalVettedAccountStore $store;

    protected function setUp(): void
    {
        $this->connection = $this->socialAccountDatabase();
        $this->store = new DbalVettedAccountStore($this->connection);
    }

    public function test_official_serves_only_the_platform_asked_for(): void
    {
        $this->store->record('tiktok', [self::verdict('one.example', 'one_on_tiktok')]);
        $this->store->record('threads', [self::verdict('two.example', 'two_on_threads')]);

        self::assertSame(['one_on_tiktok'], self::usernames($this->store->official('tiktok')));
        self::assertSame(['two_on_threads'], self::usernames($this->store->official('threads')));
        self::assertSame(['one.example'], $this->store->handles('tiktok'));
        self::assertSame(['two.example'], $this->store->handles('threads'));
    }

    public function test_record_upserts_on_platform_and_publisher_handle(): void
    {
        $this->store->record('tiktok', [self::verdict('one.example', 'first')]);
        $this->store->record('threads', [self::verdict('one.example', 'other')]);
        $this->store->record('tiktok', [self::verdict('one.example', 'second')]);

        self::assertSame(
            [
                ['platform' => 'threads', 'username' => 'other'],
                ['platform' => 'tiktok', 'username' => 'second'],
            ],
            $this->connection->fetchAllAssociative('SELECT platform, username FROM social_account ORDER BY platform'),
        );
    }

    public function test_two_publishers_may_share_one_username_on_one_platform(): void
    {
        $this->store->record('threads', [
            self::verdict('one.example', 'shared'),
            self::verdict('two.example', 'shared'),
        ]);

        self::assertSame(['shared', 'shared'], self::usernames($this->store->official('threads')));
    }

    public function test_record_leaves_the_other_platform_untouched(): void
    {
        $this->store->record('tiktok', [self::verdict('one.example', 'kept')]);
        $before = $this->connection->fetchAllAssociative('SELECT * FROM social_account');

        $this->store->record('threads', [new AccountVerdict(
            publisherHandle: 'one.example',
            username: null,
            official: false,
            evidenceUrl: null,
            reason: 'none declared',
            judgedBy: 'a later run',
            lastPostedOn: null,
            evidence: null,
        )]);

        self::assertSame(
            $before,
            $this->connection->fetchAllAssociative("SELECT * FROM social_account WHERE platform = 'tiktok'"),
        );
    }

    public function test_a_verdict_keeps_the_member_who_recorded_it(): void
    {
        $this->store->record('tiktok', [self::verdict('one.example', 'one')], 42);

        self::assertSame(42, (int) $this->connection->fetchOne('SELECT recorded_by FROM social_account'));
    }

    public function test_a_publisher_nobody_follows_is_refused_and_nothing_is_stored(): void
    {
        try {
            $this->store->record('tiktok', [self::verdict('one.example', 'one'), self::verdict('stranger.example', 'x')]);
            self::fail('an unknown publisher was stored');
        } catch (\InvalidArgumentException $refused) {
            self::assertStringContainsString('stranger.example', $refused->getMessage());
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM social_account'));
    }

    private static function verdict(string $handle, string $username): AccountVerdict
    {
        return new AccountVerdict(
            publisherHandle: $handle,
            username: $username,
            official: true,
            evidenceUrl: 'https://' . $handle . '/about',
            reason: 'declared',
            judgedBy: 'a run',
            lastPostedOn: '2026-12-28',
            evidence: null,
        );
    }

    /**
     * @param list<VettedAccountDto> $accounts
     * @return list<string>
     */
    private static function usernames(array $accounts): array
    {
        return array_map(static fn (VettedAccountDto $account): string => $account->username, $accounts);
    }
}

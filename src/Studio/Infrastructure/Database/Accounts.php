<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Database;

use App\Newsletter\Infrastructure\Crypto\StaticEncryptionKey;
use App\Newsletter\Infrastructure\Doctrine\Type\EncryptedStringType;
use App\Studio\Domain\StudioRefusal;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

final class Accounts
{
    public function __construct(
        private readonly Connection $connection,
        private readonly StaticEncryptionKey $key,
        private readonly ClockInterface $clock,
    ) {
    }

    /** Records that the holder of this identity is here, under the handle it now has. */
    public function greet(string $did, string $handle): void
    {
        $this->connection->executeStatement(
            'INSERT INTO studio_account (did, handle, used_at) VALUES (:did, :handle, :now)
             ON CONFLICT (did) DO UPDATE SET handle = excluded.handle, used_at = excluded.used_at',
            ['did' => $did, 'handle' => $handle, 'now' => $this->now()],
        );
        if ($this->isBarred($did)) {
            throw new StudioRefusal('barred', 403);
        }
    }

    public function isBarred(string $did): bool
    {
        return (int) $this->connection->fetchOne('SELECT barred FROM studio_account WHERE did = ?', [$did]) === 1;
    }

    public function handleOf(string $did): string
    {
        return (string) $this->connection->fetchOne('SELECT handle FROM studio_account WHERE did = ?', [$did]);
    }

    public function keepTokens(string $did, string $openId, string $access, string $refresh, int $accessEndsAt): void
    {
        $this->connection->update('studio_account', [
            'tiktok_open_id' => $openId,
            'tiktok_access' => $this->seal($access),
            'tiktok_refresh' => $this->seal($refresh),
            'tiktok_access_ends_at' => $accessEndsAt,
        ], ['did' => $did]);
    }

    public function noteConnected(string $did): void
    {
        $this->connection->update('studio_account', ['tiktok_connected_at' => $this->now()], ['did' => $did]);
    }

    public function bar(string $did): void
    {
        $this->connection->executeStatement(
            'INSERT INTO studio_account (did, handle, used_at, barred) VALUES (:did, :did, :now, 1) ON CONFLICT (did) DO UPDATE SET barred = 1',
            ['did' => $did, 'now' => $this->now()],
        );
    }

    public function readmit(string $did): void
    {
        $this->connection->update('studio_account', ['barred' => 0], ['did' => $did]);
    }

    /** The account now under this handle, or under this very identifier. */
    public function named(string $name): ?string
    {
        $did = $this->connection->fetchOne('SELECT did FROM studio_account WHERE did = :name OR handle = :name ORDER BY used_at DESC', ['name' => $name]);

        return $did === false ? null : (string) $did;
    }

    public function dropTokens(string $did): void
    {
        $this->connection->update('studio_account', [
            'tiktok_open_id' => null,
            'tiktok_access' => null,
            'tiktok_refresh' => null,
            'tiktok_access_ends_at' => null,
            'tiktok_connected_at' => null,
        ], ['did' => $did]);
    }

    /** @return array{openId: string, access: string, refresh: string, accessEndsAt: int}|null */
    public function tokensOf(string $did): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT tiktok_open_id, tiktok_access, tiktok_refresh, tiktok_access_ends_at FROM studio_account WHERE did = ?',
            [$did],
        );
        if ($row === false || $row['tiktok_refresh'] === null) {
            return null;
        }
        $access = $this->open((string) $row['tiktok_access']);
        $refresh = $this->open((string) $row['tiktok_refresh']);

        return $access === null || $refresh === null ? null : [
            'openId' => (string) $row['tiktok_open_id'],
            'access' => $access,
            'refresh' => $refresh,
            'accessEndsAt' => (int) $row['tiktok_access_ends_at'],
        ];
    }

    /** @return list<string> who had this TikTok account connected at that moment */
    public function heldBy(string $openId, int $at): array
    {
        return array_map(strval(...), $this->connection->fetchFirstColumn(
            'SELECT did FROM studio_account WHERE tiktok_open_id = ? AND (tiktok_connected_at IS NULL OR tiktok_connected_at <= ?)',
            [$openId, $at],
        ));
    }

    /** @return list<string> connected accounts nobody used since, with nothing waiting to go out */
    public function idleSince(int $moment): array
    {
        return array_map(strval(...), $this->connection->fetchFirstColumn(
            "SELECT did FROM studio_account a
              WHERE tiktok_refresh IS NOT NULL AND used_at < ?
                AND NOT EXISTS (SELECT 1 FROM studio_publication p
                                 WHERE p.did = a.did AND p.state IN ('scheduled', 'sending', 'processing'))",
            [$moment],
        ));
    }

    /** Erases who has not come back in ninety days; a barred identity stays barred. */
    public function forgetIdle(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM studio_account WHERE barred = 0 AND tiktok_refresh IS NULL AND used_at < ?
                AND NOT EXISTS (SELECT 1 FROM studio_session s WHERE s.did = studio_account.did)
                AND NOT EXISTS (SELECT 1 FROM studio_render r WHERE r.did = studio_account.did)
                AND NOT EXISTS (SELECT 1 FROM studio_publication p WHERE p.did = studio_account.did)',
            [$this->now() - 90 * 86_400],
        );
    }

    private function seal(string $plain): string
    {
        return base64_encode(EncryptedStringType::encrypt($plain, $this->key->next() ?? $this->key->primary()));
    }

    private function open(string $sealed): ?string
    {
        $raw = (string) base64_decode($sealed, true);
        $next = $this->key->next();

        return EncryptedStringType::decrypt($raw, $this->key->primary())
            ?? ($next === null ? null : EncryptedStringType::decrypt($raw, $next));
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}

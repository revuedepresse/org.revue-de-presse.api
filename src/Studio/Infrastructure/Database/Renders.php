<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Database;

use App\Studio\Domain\StudioRefusal;
use App\Studio\Infrastructure\Media\Videos;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Videos asked for, made one at a time, oldest first.
 */
final class Renders
{
    public const KEPT_SECONDS = 86_400;
    private const A_DAY = 5;
    private const MOST_WAITING = 20;
    private const MOST_KEPT = 500;
    private const ABANDONED_SECONDS = 900;
    private const MOST_ATTEMPTS = 2;

    public function __construct(
        private readonly Connection $connection,
        private readonly Videos $videos,
        private readonly ClockInterface $clock,
    ) {
    }

    /** Refuses before anything is read from Bluesky on the asker's behalf. */
    public function assertRoomFor(string $did): void
    {
        $waiting = "SELECT COUNT(*) FROM studio_render WHERE state IN ('queued', 'rendering')";
        if ((int) $this->connection->fetchOne($waiting . ' AND did = ?', [$did]) > 0) {
            throw new StudioRefusal('render-pending', 409);
        }
        $midnight = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->setTime(0, 0)->getTimestamp();
        if ((int) $this->connection->fetchOne('SELECT COUNT(*) FROM studio_render WHERE did = ? AND created_at >= ?', [$did, $midnight]) >= self::A_DAY) {
            throw new StudioRefusal('daily-limit', 429);
        }
        $kept = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM studio_render WHERE state = 'ready'");
        if ($kept >= self::MOST_KEPT || !$this->videos->hasRoom() || (int) $this->connection->fetchOne($waiting) >= self::MOST_WAITING) {
            throw new StudioRefusal('busy', 503);
        }
    }

    /** @param list<array<string, mixed>> $cards */
    public function ask(string $did, string $list, string $day, int $days, array $cards): string
    {
        $this->assertRoomFor($did);
        $id = Uuid::v7()->toRfc4122();
        try {
            $this->connection->insert('studio_render', [
                'id' => $id,
                'did' => $did,
                'list' => $list,
                'day' => $day,
                'days' => $days,
                'cards' => json_encode($cards, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'state' => 'queued',
                'created_at' => $this->now(),
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            throw new StudioRefusal('render-pending', 409, $exception);
        }

        return $id;
    }

    /** @return array<string, mixed> */
    public function of(string $did, string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM studio_render WHERE id = ? AND did = ?', [$id, $did]);

        return $row === false ? throw new StudioRefusal('not-found', 404) : $row;
    }

    /** @return array<string, mixed>|null the latest video that no post has taken yet */
    public function latestOf(string $did): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT * FROM studio_render r WHERE did = ? AND state <> 'gone' AND NOT EXISTS (
                SELECT 1 FROM studio_publication p WHERE p.render_id = r.id
                AND p.state IN ('scheduled', 'sending', 'processing', 'published', 'uncertain')
            ) ORDER BY created_at DESC, id DESC LIMIT 1",
            [$did],
        );

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $render */
    public function placeOf(array $render): ?int
    {
        if ($render['state'] !== 'queued') {
            return null;
        }

        return 1 + (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM studio_render
              WHERE state = 'rendering' OR (state = 'queued' AND (created_at < :at OR (created_at = :at AND id < :id)))",
            ['at' => $render['created_at'], 'id' => $render['id']],
        );
    }

    /** @return array{id: string, claim: string, cards: list<array<string, mixed>>}|null the next video to make, when none is being made */
    public function claim(): ?array
    {
        $this->releaseAbandoned();
        $id = $this->connection->fetchOne("SELECT id FROM studio_render WHERE state = 'queued' ORDER BY created_at, id LIMIT 1");
        if ($id === false) {
            return null;
        }
        $claim = bin2hex(random_bytes(24));
        $claimed = $this->connection->executeStatement(
            "UPDATE studio_render SET state = 'rendering', claimed_at = :now, claim_hash = :claim, attempts = attempts + 1
              WHERE id = :id AND state = 'queued'
                AND NOT EXISTS (SELECT 1 FROM studio_render r WHERE r.state = 'rendering')",
            ['now' => $this->now(), 'id' => $id, 'claim' => hash('sha256', $claim)],
        );
        if ($claimed !== 1) {
            return null;
        }

        return [
            'id' => (string) $id,
            'claim' => $claim,
            'cards' => json_decode((string) $this->connection->fetchOne('SELECT cards FROM studio_render WHERE id = ?', [$id]), true, 32, JSON_THROW_ON_ERROR),
        ];
    }

    /** @param resource $stream */
    public function deliver(string $id, string $claim, $stream, ?int $bytes = null): void
    {
        if ($this->connection->fetchOne("SELECT 1 FROM studio_render WHERE id = ? AND state = 'rendering' AND claim_hash = ?", [$id, hash('sha256', $claim)]) === false) {
            throw new StudioRefusal('not-found', 404);
        }
        $token = $this->videos->keep($stream, $bytes);
        $kept = $this->connection->executeStatement(
            "UPDATE studio_render SET state = 'ready', video_token = ?, ends_at = ? WHERE id = ? AND state = 'rendering' AND claim_hash = ?",
            [$token, $this->now() + self::KEPT_SECONDS, $id, hash('sha256', $claim)],
        );
        if ($kept !== 1) {
            $this->videos->drop($token);
            throw new StudioRefusal('not-found', 404);
        }
    }

    public function fail(string $id, string $claim): void
    {
        $this->connection->executeStatement("UPDATE studio_render SET state = 'failed', cards = '[]' WHERE id = ? AND state = 'rendering' AND claim_hash = ?", [$id, hash('sha256', $claim)]);
    }

    /** Whether a video can still be shown, and for how long it has to be. */
    public function isServed(string $token): bool
    {
        return $this->connection->fetchOne(
            "SELECT 1 FROM studio_render WHERE video_token = ? AND state = 'ready' AND ends_at > ?",
            [$token, $this->now()],
        ) !== false;
    }

    public function keepUntil(string $id, int $moment): void
    {
        $this->connection->executeStatement('UPDATE studio_render SET ends_at = ? WHERE id = ? AND ends_at < ?', [$moment, $id, $moment]);
    }

    /** The video has served, and goes at the next tidying. */
    public function letGo(string $id): void
    {
        $this->connection->executeStatement('UPDATE studio_render SET ends_at = ? WHERE id = ?', [$this->now(), $id]);
    }

    /** A post that will not go out leaves its video the day any other has. */
    public function giveBack(string $id): void
    {
        $this->connection->executeStatement('UPDATE studio_render SET ends_at = claimed_at + ? WHERE id = ?', [self::KEPT_SECONDS, $id]);
    }

    public function dropAllOf(string $did): void
    {
        $this->connection->executeStatement("UPDATE studio_render SET state = 'failed', cards = '[]' WHERE did = ? AND state IN ('queued', 'rendering')", [$did]);
        $this->connection->executeStatement("UPDATE studio_render SET ends_at = ? WHERE did = ? AND state = 'ready'", [$this->now(), $did]);
        $this->tidy();
    }

    public function tidy(): void
    {
        $ended = $this->connection->fetchAllAssociative(
            "SELECT id, video_token FROM studio_render WHERE state = 'ready' AND ends_at <= ?",
            [$this->now()],
        );
        foreach ($ended as $render) {
            if (!$this->videos->drop((string) $render['video_token'])) {
                continue;
            }
            $this->connection->update('studio_render', ['state' => 'gone', 'video_token' => null, 'cards' => '[]'], ['id' => $render['id']]);
        }
        $this->connection->executeStatement(
            "DELETE FROM studio_render WHERE state IN ('gone', 'failed') AND created_at < ?",
            [$this->now() - 90 * 86_400],
        );
    }

    private function releaseAbandoned(): void
    {
        $before = $this->now() - self::ABANDONED_SECONDS;
        $this->connection->executeStatement(
            "UPDATE studio_render SET cards = CASE WHEN attempts >= ? THEN '[]' ELSE cards END, state = CASE WHEN attempts >= ? THEN 'failed' ELSE 'queued' END WHERE state = 'rendering' AND claimed_at < ?",
            [self::MOST_ATTEMPTS, self::MOST_ATTEMPTS, $before],
        );
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}

<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Database;

use App\Studio\Domain\Choices;
use App\Studio\Domain\StudioRefusal;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Posts asked for and what became of them.
 *
 * scheduled → sending → processing → published or failed. Refused, cancelled,
 * missed and uncertain are final too. Uncertain is a post TikTok may have
 * taken: it is never sent again.
 */
final class Publications
{
    private const SOONEST_SECONDS = 900;
    private const LATEST_SECONDS = 30 * 86_400;
    private const MOST_SCHEDULED = 10;
    private const MISSED_AFTER_SECONDS = 3_600;
    private const LOST_AFTER_SECONDS = 600;

    public function __construct(private readonly Connection $connection, private readonly ClockInterface $clock)
    {
    }

    public function add(string $did, string $renderId, string $openId, Choices $choices, ?int $at, string $zone): string
    {
        if ($at !== null) {
            $this->assertInReach($at);
            $waiting = "SELECT COUNT(*) FROM studio_publication WHERE did = ? AND state = 'scheduled' AND immediate = 0";
            if ((int) $this->connection->fetchOne($waiting, [$did]) >= self::MOST_SCHEDULED) {
                throw new StudioRefusal('too-many-scheduled', 409);
            }
        }

        $id = Uuid::v7()->toRfc4122();
        try {
            $this->connection->insert('studio_publication', [
                'id' => $id,
                'did' => $did,
                'render_id' => $renderId,
                'tiktok_open_id' => $openId,
                'choices' => json_encode($choices->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'zone' => $zone,
                'immediate' => $at === null ? 1 : 0,
                'due_at' => $at ?? $this->now(),
                'state' => 'scheduled',
                'created_at' => $this->now(),
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            throw new StudioRefusal('already-published', 409, $exception);
        }

        return $id;
    }

    /** @return array<string, mixed> */
    public function of(string $did, string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM studio_publication WHERE id = ? AND did = ?', [$id, $did]);

        return $row === false ? throw new StudioRefusal('not-found', 404) : $row;
    }

    /** @return list<array<string, mixed>> */
    public function allOf(string $did): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM studio_publication WHERE did = ? ORDER BY due_at DESC, id DESC LIMIT 50',
            [$did],
        );
    }

    public function move(string $did, string $id, int $at): void
    {
        $this->of($did, $id);
        $this->assertInReach($at);
        $moved = $this->connection->executeStatement(
            "UPDATE studio_publication SET due_at = ? WHERE id = ? AND did = ? AND state = 'scheduled' AND immediate = 0",
            [$at, $id, $did],
        );
        if ($moved !== 1) {
            throw new StudioRefusal('already-started', 409);
        }
    }

    public function cancel(string $did, string $id): void
    {
        $this->of($did, $id);
        if ($this->settle($id, 'scheduled', 'cancelled') !== true) {
            throw new StudioRefusal('already-started', 409);
        }
    }

    public function cancelAllOf(string $did): void
    {
        $this->connection->executeStatement("UPDATE studio_publication SET state = 'cancelled' WHERE did = ? AND state = 'scheduled'", [$did]);
    }

    public function cancelThoseForAnotherThan(string $did, string $openId): void
    {
        $this->connection->executeStatement(
            "UPDATE studio_publication SET state = 'cancelled' WHERE did = ? AND state = 'scheduled' AND tiktok_open_id <> ?",
            [$did, $openId],
        );
    }

    /** Takes a post to send it. Only one caller is ever told yes. */
    public function start(string $id): bool
    {
        return $this->connection->executeStatement(
            "UPDATE studio_publication SET state = 'sending', started_at = :now WHERE id = :id AND state = 'scheduled' AND due_at <= :now",
            ['now' => $this->now(), 'id' => $id],
        ) === 1;
    }

    public function accepted(string $id, string $publishId): void
    {
        $this->connection->update('studio_publication', ['state' => 'processing', 'publish_id' => $publishId], ['id' => $id, 'state' => 'sending']);
    }

    public function settle(string $id, string $from, string $to, ?string $reason = null, ?string $postId = null): bool
    {
        return $this->connection->executeStatement(
            'UPDATE studio_publication SET state = ?, reason = ?, post_id = ? WHERE id = ? AND state = ?',
            [$to, $reason, $postId, $id, $from],
        ) === 1;
    }

    /** @return list<array<string, mixed>> scheduled posts given up on, as their hour has passed */
    public function miss(): array
    {
        $late = $this->connection->fetchAllAssociative(
            "SELECT * FROM studio_publication WHERE state = 'scheduled' AND due_at < ?",
            [$this->now() - self::MISSED_AFTER_SECONDS],
        );

        return array_values(array_filter($late, fn (array $row): bool => $this->settle((string) $row['id'], 'scheduled', 'missed')));
    }

    /** A sending that never ended: TikTok may have the post, so it is left alone. */
    public function giveUpOnLost(): void
    {
        $this->connection->executeStatement(
            "UPDATE studio_publication SET state = 'uncertain' WHERE state = 'sending' AND started_at < ?",
            [$this->now() - self::LOST_AFTER_SECONDS],
        );
        $this->connection->executeStatement(
            "UPDATE studio_publication SET state = 'uncertain' WHERE state = 'processing' AND started_at < ?",
            [$this->now() - 86_400],
        );
    }

    /** @return list<array<string, mixed>> */
    public function due(): array
    {
        return $this->connection->fetchAllAssociative(
            "SELECT * FROM studio_publication WHERE state = 'scheduled' AND immediate = 0 AND due_at <= ? ORDER BY due_at LIMIT 50",
            [$this->now()],
        );
    }

    /** @return list<array<string, mixed>> */
    public function inProgress(): array
    {
        return $this->connection->fetchAllAssociative("SELECT * FROM studio_publication WHERE state = 'processing' ORDER BY started_at LIMIT 50");
    }

    public function forgetOld(): void
    {
        $this->connection->executeStatement(
            "DELETE FROM studio_publication WHERE created_at < ? AND state NOT IN ('scheduled', 'sending', 'processing')",
            [$this->now() - 90 * 86_400],
        );
    }

    private function assertInReach(int $at): void
    {
        $ahead = $at - $this->now();
        if ($ahead < self::SOONEST_SECONDS || $ahead > self::LATEST_SECONDS) {
            throw new StudioRefusal('bad-time');
        }
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}

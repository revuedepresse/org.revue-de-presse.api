<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database;

use App\NewsReview\Domain\Replay\RankingFrame;
use App\NewsReview\Domain\Replay\RankingFrameStore;
use App\NewsReview\Domain\Replay\RankingPlace;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use Doctrine\DBAL\Connection;

final readonly class DbalRankingFrameStore implements RankingFrameStore
{
    public function __construct(private Connection $connection)
    {
    }

    public function record(PublisherList $list, Ranking $ranking, RankingFrame $frame): bool
    {
        if ($frame->places === []) {
            return false;
        }

        $previous = $this->latest($list, $ranking);
        if ($previous !== null && $previous->signature() === $frame->signature()) {
            return false;
        }

        $this->connection->transactional(function (Connection $connection) use ($list, $ranking, $frame): void {
            foreach ($frame->places as $place) {
                $connection->executeStatement(
                    <<<SQL
INSERT INTO ranking_frame (list, ranking, snapshot_at, place, publication_id, reposts, likes, day, source)
VALUES (:list, :ranking, :snapshotAt, :place, :publicationId, :reposts, :likes, :day, :source)
ON CONFLICT (list, ranking, snapshot_at, place) DO NOTHING
SQL,
                    [
                        'list'          => $list->value,
                        'ranking'       => $ranking->value,
                        'snapshotAt'    => $frame->snapshotAt->format('Y-m-d H:i:sP'),
                        'place'         => $place->place,
                        'publicationId' => $place->publicationId,
                        'reposts'       => $place->reposts,
                        'likes'         => $place->likes,
                        'day'           => $frame->day,
                        'source'        => $frame->source,
                    ],
                );
            }
        });

        return true;
    }

    public function at(PublisherList $list, Ranking $ranking, \DateTimeImmutable $moment): ?RankingFrame
    {
        return $this->read($list, $ranking, $moment);
    }

    public function latest(PublisherList $list, Ranking $ranking): ?RankingFrame
    {
        return $this->read($list, $ranking, null);
    }

    public function leadChanges(
        PublisherList $list,
        Ranking $ranking,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
SELECT snapshot_at
  FROM (
        SELECT snapshot_at,
               publication_id,
               LAG(publication_id) OVER (ORDER BY snapshot_at) AS previous
          FROM ranking_frame
         WHERE list = :list
           AND ranking = :ranking
           AND place = 1
           AND snapshot_at >= :from
           AND snapshot_at <= :to
       ) lead_held
 WHERE previous IS DISTINCT FROM publication_id
 ORDER BY snapshot_at
SQL,
            [
                'list'    => $list->value,
                'ranking' => $ranking->value,
                'from'    => $from->format('Y-m-d H:i:sP'),
                'to'      => $to->format('Y-m-d H:i:sP'),
            ],
        );

        return array_map(
            static fn (array $row): \DateTimeImmutable => new \DateTimeImmutable((string) $row['snapshot_at']),
            $rows,
        );
    }

    public function trajectory(
        PublisherList $list,
        Ranking $ranking,
        string $publicationId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
SELECT snapshot_at, place, reposts, likes
  FROM ranking_frame
 WHERE list = :list
   AND ranking = :ranking
   AND publication_id = :publicationId
   AND snapshot_at >= :from
   AND snapshot_at <= :to
 ORDER BY snapshot_at
SQL,
            [
                'list'          => $list->value,
                'ranking'       => $ranking->value,
                'publicationId' => $publicationId,
                'from'          => $from->format('Y-m-d H:i:sP'),
                'to'            => $to->format('Y-m-d H:i:sP'),
            ],
        );

        return array_map(static fn (array $row): array => [
            'snapshotAt' => (new \DateTimeImmutable((string) $row['snapshot_at']))->format(\DateTimeInterface::ATOM),
            'place'      => (int) $row['place'],
            'reposts'    => (int) $row['reposts'],
            'likes'      => (int) $row['likes'],
        ], $rows);
    }

    private function read(PublisherList $list, Ranking $ranking, ?\DateTimeImmutable $moment): ?RankingFrame
    {
        $bound = $moment === null
            ? 'SELECT MAX(snapshot_at) FROM ranking_frame WHERE list = :list AND ranking = :ranking'
            : 'SELECT MAX(snapshot_at) FROM ranking_frame WHERE list = :list AND ranking = :ranking AND snapshot_at <= :moment';

        $parameters = ['list' => $list->value, 'ranking' => $ranking->value];
        if ($moment !== null) {
            $parameters['moment'] = $moment->format('Y-m-d H:i:sP');
        }

        $rows = $this->connection->fetchAllAssociative(
            sprintf(
                <<<SQL
SELECT snapshot_at, day, source, place, publication_id, reposts, likes
  FROM ranking_frame
 WHERE list = :list
   AND ranking = :ranking
   AND snapshot_at = (%s)
 ORDER BY place
SQL,
                $bound,
            ),
            $parameters,
        );

        if ($rows === []) {
            return null;
        }

        return new RankingFrame(
            new \DateTimeImmutable((string) $rows[0]['snapshot_at']),
            (string) $rows[0]['day'],
            array_map(static fn (array $row): RankingPlace => new RankingPlace(
                (int) $row['place'],
                (string) $row['publication_id'],
                (int) $row['reposts'],
                (int) $row['likes'],
            ), $rows),
            (string) $rows[0]['source'],
        );
    }
}

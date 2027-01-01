<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Repository;

use App\NewsReview\Domain\Snapshot\PicturesInDocument;
use App\NewsReview\Domain\Picture\SketchedRecords;
use App\NewsReview\Domain\Snapshot\CurrentDayReader;
use App\NewsReview\Domain\Snapshot\PublicationText;
use App\NewsReview\Domain\Snapshot\PublisherList;
use Doctrine\DBAL\ArrayParameterType;
use App\NewsReview\Infrastructure\Snapshot\PublisherListUris;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The day in progress, ranked from the counters already collected for it.
 *
 * A settled day is rebuilt from each post's full like and repost timeline,
 * which is the only way to say what a past cut-off held, and far too much
 * reaching out to do while somebody waits for a page. A running day has no
 * cut-off to reconstruct: the reading that matters is the latest one taken,
 * and it is already stored next to the post.
 */
final class DbalCurrentDayReader implements CurrentDayReader
{
    private const PLACES = 10;
    private const PARIS = 'Europe/Paris';

    public function __construct(
        private readonly Connection $connection,
        private readonly PublisherListUris $listUris,
        private readonly SketchedRecords $sketched,
        private readonly PicturesInDocument $pictures = new PicturesInDocument(),
    ) {
    }

    /**
     * @return list<array<string, mixed>> rows ordered as the ranking puts them
     */
    public function read(string $day, PublisherList $list): array
    {
        $starts = new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone(self::PARIS));
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
WITH best AS (
  SELECT DISTINCT ON (p.screen_name)
         p.document_id,
         p.screen_name,
         COALESCE(NULLIF(BTRIM(u.usr_avatar), ''), p.avatar_url) AS avatar_url,
         p.text,
         p.document,
         p.published_at,
         counted.total_retweets  AS reposts,
         counted.total_favorites AS likes
    FROM publication p
    JOIN weaving_user u ON u.usr_twitter_username = p.screen_name
    JOIN publishers_list l ON l.screen_name = u.usr_twitter_id
    LEFT JOIN LATERAL (
      SELECT s.total_retweets, s.total_favorites
        FROM status_popularity s
       WHERE s.publication_id = p.document_id
         AND s.measured_by = 'fetch'
       ORDER BY s.checked_at DESC
       LIMIT 1
    ) counted ON true
   WHERE l.name IN (:lists)
     AND l.deleted_at IS NULL
     AND p.published_at >= :starts_at
     AND p.published_at <  :ends_at
     AND p.document_id LIKE 'at://%'
   ORDER BY p.screen_name,
            counted.total_retweets DESC NULLS LAST,
            counted.total_favorites DESC NULLS LAST
)
SELECT * FROM best
 ORDER BY reposts DESC NULLS LAST, likes DESC NULLS LAST
 LIMIT :places
SQL,
            [
                'lists' => $this->listUris->of($list),
                'starts_at' => $starts->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                'ends_at' => $starts->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                'places' => self::PLACES,
            ],
            ['lists' => ArrayParameterType::STRING, 'places' => ParameterType::INTEGER],
        );

        $pictures = $this->pictures;

        return $this->sketched->of(array_map(
            static fn(array $row): array => [
                'publication_id' => (string) $row['document_id'],
                'screen_name'    => (string) $row['screen_name'],
                'avatar_url'     => $row['avatar_url'] === null ? null : (string) $row['avatar_url'],
                'text'           => PublicationText::decode($row['text'] === null ? null : (string) $row['text']),
                'date'           => self::asSnapshotDate($row['published_at'] === null ? null : (string) $row['published_at']),
                'reposts'        => (int) ($row['reposts'] ?? 0),
                'likes'          => (int) ($row['likes'] ?? 0),
                'illustrations'  => $pictures->of(
                    isset($row['document']) ? (string) $row['document'] : null,
                ),
            ],
            $rows,
        ));
    }

    /** Dates a post the way a stored snapshot dates one. */
    private static function asSnapshotDate(?string $storedAt): ?string
    {
        if ($storedAt === null || $storedAt === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $storedAt)
            ?: new \DateTimeImmutable($storedAt);

        return $parsed->format('Y-m-d\TH:i:s');
    }
}

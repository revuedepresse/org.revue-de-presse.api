<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database;

use App\NewsReview\Domain\Publisher\AccountVerdict;
use App\NewsReview\Domain\Publisher\VettedAccountDto;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class DbalVettedAccountStore
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<VettedAccountDto>
     */
    public function official(string $platform): array
    {
        $rows = $this->connection->fetchAllAssociative(<<<SQL
SELECT publisher_handle, username, evidence_url, reason, last_posted_on, gathered_at
FROM social_account
WHERE platform = :platform AND official AND username IS NOT NULL
ORDER BY publisher_handle
SQL, ['platform' => $platform]);

        return array_map(
            static fn (array $row): VettedAccountDto => new VettedAccountDto(
                publisherHandle: (string) $row['publisher_handle'],
                username: (string) $row['username'],
                evidenceUrl: (string) $row['evidence_url'],
                reason: $row['reason'] === null ? null : (string) $row['reason'],
                lastPostedOn: $row['last_posted_on'] === null
                    ? null
                    : substr((string) $row['last_posted_on'], 0, 10),
                confirmedOn: $row['gathered_at'] === null
                    ? null
                    : substr((string) $row['gathered_at'], 0, 10),
            ),
            $rows,
        );
    }

    /**
     * @return list<string>
     */
    public function handles(string $platform): array
    {
        return array_map(
            static fn (array $row): string => (string) $row['publisher_handle'],
            $this->connection->fetchAllAssociative(
                'SELECT publisher_handle FROM social_account WHERE platform = :platform',
                ['platform' => $platform],
            ),
        );
    }

    /**
     * @param list<AccountVerdict> $verdicts
     */
    public function record(string $platform, array $verdicts): int
    {
        if ($verdicts === []) {
            return 0;
        }

        $this->connection->transactional(function (Connection $connection) use ($platform, $verdicts): void {
            foreach ($verdicts as $verdict) {
                $connection->executeStatement(<<<SQL
INSERT INTO social_account
    (platform, publisher_handle, username, official, evidence_url, reason, judged_by, judged_at,
     last_posted_on, evidence, gathered_at)
VALUES (:platform, :handle, :username, :official, :evidenceUrl, :reason, :judgedBy, NOW(),
        :lastPostedOn, CAST(:evidence AS JSONB), NOW())
ON CONFLICT (platform, publisher_handle) DO UPDATE SET
    username       = EXCLUDED.username,
    official       = EXCLUDED.official,
    evidence_url   = EXCLUDED.evidence_url,
    reason         = EXCLUDED.reason,
    judged_by      = EXCLUDED.judged_by,
    judged_at      = EXCLUDED.judged_at,
    last_posted_on = EXCLUDED.last_posted_on,
    evidence       = EXCLUDED.evidence,
    gathered_at    = EXCLUDED.gathered_at
SQL, [
                    'platform'     => $platform,
                    'handle'       => $verdict->publisherHandle,
                    'username'     => $verdict->username,
                    'official'     => $verdict->official,
                    'evidenceUrl'  => $verdict->evidenceUrl,
                    'reason'       => $verdict->reason,
                    'judgedBy'     => $verdict->judgedBy,
                    'lastPostedOn' => $verdict->lastPostedOn,
                    'evidence'     => $verdict->evidence === null
                        ? null
                        : json_encode($verdict->evidence, JSON_THROW_ON_ERROR),
                ], [
                    'official' => ParameterType::BOOLEAN,
                ]);
            }
        });

        return count($verdicts);
    }
}

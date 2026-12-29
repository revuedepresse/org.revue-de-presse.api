<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Repository;

use App\NewsReview\Domain\Snapshot\OutletAvatars;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * The avatar each outlet shows now, from the column the collector keeps
 * current.
 */
final class DbalOutletAvatars implements OutletAvatars
{
    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function currentFor(array $handles): array
    {
        if ($handles === []) {
            return [];
        }

        $sql = <<<SQL
            SELECT usr_twitter_username AS handle,
                   BTRIM(usr_avatar)    AS avatar
            FROM weaving_user
            WHERE usr_twitter_username IN (:handles)
              AND usr_avatar IS NOT NULL
              AND BTRIM(usr_avatar) <> ''
            SQL;

        try {
            $rows = $this->connection->fetchAllAssociative(
                $sql,
                ['handles' => $handles],
                ['handles' => ArrayParameterType::STRING],
            );
        } catch (\Throwable $failed) {
            // A settled day is readable without this: every record carries
            // the address it was written with. Losing the current ones is
            // worth less than losing the day.
            $this->logger->warning('current avatars unavailable', ['error' => $failed->getMessage()]);

            return [];
        }

        $current = [];

        foreach ($rows as $row) {
            $handle = $row['handle'] ?? null;
            $avatar = $row['avatar'] ?? null;

            if (is_string($handle) && is_string($avatar)) {
                $current[$handle] = $avatar;
            }
        }

        return $current;
    }
}

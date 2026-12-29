<?php

declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Repository;

use App\NewsReview\Domain\Snapshot\PicturesInDocument;
use App\NewsReview\Domain\Snapshot\PostPictures;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

final class DbalPostPictures implements PostPictures
{
    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly PicturesInDocument $pictures = new PicturesInDocument(),
    ) {
    }

    public function forPublications(array $publicationIds): array
    {
        if ($publicationIds === []) {
            return [];
        }

        try {
            $rows = $this->connection->fetchAllAssociative(
                <<<'SQL'
                SELECT document_id, document
                FROM publication
                WHERE document_id IN (:ids)
                  AND document IS NOT NULL
                SQL,
                ['ids' => $publicationIds],
                ['ids' => ArrayParameterType::STRING],
            );
        } catch (\Throwable $failed) {
            // Losing the pictures is worth less than losing the day.
            $this->logger->error('could not read the posts\' pictures', ['exception' => $failed]);

            return [];
        }

        $byPublication = [];

        foreach ($rows as $row) {
            $shown = $this->pictures->of(isset($row['document']) ? (string) $row['document'] : null);

            if ($shown !== []) {
                $byPublication[(string) $row['document_id']] = $shown;
            }
        }

        return $byPublication;
    }
}

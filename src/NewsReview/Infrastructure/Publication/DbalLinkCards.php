<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Publication;

use App\NewsReview\Domain\Publication\LinkCard;
use App\NewsReview\Domain\Publication\LinkCards;
use App\NewsReview\Domain\Snapshot\PublicationText;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class DbalLinkCards implements LinkCards
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param  list<string>            $publicationIds
     * @return array<string, LinkCard>
     */
    public function of(array $publicationIds): array
    {
        $wanted = array_values(array_unique(array_filter($publicationIds, static fn(string $id): bool => $id !== '')));
        if ($wanted === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT document_id, document FROM publication WHERE document_id IN (:ids)',
            ['ids' => $wanted],
            ['ids' => ArrayParameterType::STRING],
        );

        $cards = [];
        foreach ($rows as $row) {
            $card = LinkCard::fromStoredRecord(PublicationText::decode($row['document'] === null ? null : (string) $row['document']));
            if ($card !== null) {
                $cards[(string) $row['document_id']] = $card;
            }
        }

        return $cards;
    }
}

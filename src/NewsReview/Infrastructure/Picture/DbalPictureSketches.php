<?php

declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Picture;

use App\NewsReview\Domain\Picture\PictureSketch;
use App\NewsReview\Domain\Picture\PictureSketches;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

final readonly class DbalPictureSketches implements PictureSketches
{
    public function __construct(private Connection $connection, private LoggerInterface $logger)
    {
    }

    public function of(array $addresses): array
    {
        if ($addresses === []) {
            return [];
        }

        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT address, code FROM picture_sketch WHERE address IN (:addresses)',
                ['addresses' => $addresses],
                ['addresses' => ArrayParameterType::STRING],
            );
        } catch (\Throwable $failed) {
            // A day without its sketches is still the day.
            $this->logger->error('could not read the pictures\' sketches', ['exception' => $failed]);

            return [];
        }

        $codes = [];

        foreach ($rows as $row) {
            $codes[(string) $row['address']] = (string) $row['code'];
        }

        return $codes;
    }

    public function keep(string $address, PictureSketch $sketch): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
            INSERT INTO picture_sketch (address, code) VALUES (:address, :code)
            ON CONFLICT (address) DO UPDATE SET code = excluded.code
            SQL,
            ['address' => $address, 'code' => $sketch->code],
        );
    }
}

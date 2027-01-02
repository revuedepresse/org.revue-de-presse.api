<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Database;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

final class Sessions
{
    public const SECONDS = 86_400;

    public function __construct(
        private readonly Connection $connection,
        private readonly Accounts $accounts,
        private readonly ClockInterface $clock,
    ) {
    }

    public function open(string $did, string $handle): string
    {
        $this->accounts->greet($did, $handle);

        $token = bin2hex(random_bytes(32));
        $this->connection->insert('studio_session', [
            'token_hash' => hash('sha256', $token),
            'did' => $did,
            'ends_at' => $this->clock->now()->getTimestamp() + self::SECONDS,
        ]);

        return $token;
    }

    public function accountOf(string $token): ?string
    {
        $did = $this->connection->fetchOne(
            'SELECT did FROM studio_session WHERE token_hash = ? AND ends_at > ?',
            [hash('sha256', $token), $this->clock->now()->getTimestamp()],
        );

        return $did === false ? null : (string) $did;
    }

    public function close(string $token): void
    {
        $this->connection->delete('studio_session', ['token_hash' => hash('sha256', $token)]);
    }

    public function forgetEnded(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM studio_session WHERE ends_at <= ?',
            [$this->clock->now()->getTimestamp()],
        );
    }
}

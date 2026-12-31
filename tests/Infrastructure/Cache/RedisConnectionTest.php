<?php
declare(strict_types=1);

namespace App\Tests\Infrastructure\Cache;

use App\Infrastructure\Cache\RedisConnection;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class RedisConnectionTest extends TestCase
{
    #[TestWith([null])]
    #[TestWith([''])]
    public function test_no_password_means_no_credentials(?string $password): void
    {
        self::assertSame('redis://cache:6379', RedisConnection::dsn('cache', '6379', $password));
    }

    public function test_the_client_is_given_the_password_as_it_was_written(): void
    {
        $client = RedisConnection::open('cache', '6379', 'p@ss:w/rd');

        self::assertInstanceOf(\Predis\ClientInterface::class, $client);
        $connection = $client->getConnection();
        self::assertInstanceOf(\Predis\Connection\NodeConnectionInterface::class, $connection);
        self::assertSame('p@ss:w/rd', $connection->getParameters()->toArray()['password'] ?? null);
    }
}

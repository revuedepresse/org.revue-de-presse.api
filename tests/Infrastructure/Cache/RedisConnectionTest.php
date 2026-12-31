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

    public function test_a_password_is_escaped(): void
    {
        self::assertSame('redis://:p%40ss%3Aw%2Frd@cache:6379', RedisConnection::dsn('cache', 6379, 'p@ss:w/rd'));
    }
}

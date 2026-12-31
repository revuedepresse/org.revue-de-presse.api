<?php
declare(strict_types=1);

namespace App\Infrastructure\Cache;

use Symfony\Component\Cache\Adapter\RedisAdapter;

final class RedisConnection
{
    public static function dsn(string $host, string|int $port, #[\SensitiveParameter] ?string $password = null): string
    {
        $credentials = $password === null || $password === '' ? '' : ':' . rawurlencode($password) . '@';

        return sprintf('redis://%s%s:%s', $credentials, $host, $port);
    }

    public static function open(string $host, string|int $port, #[\SensitiveParameter] ?string $password = null): object
    {
        return RedisAdapter::createConnection(self::dsn($host, $port, $password), ['lazy' => true]);
    }
}

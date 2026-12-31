<?php

namespace App\Infrastructure\Cache;

use Predis\Client;

class RedisCache
{
    /**
     * @var Client
     */
    private $client;

    public function __construct($host, $port, #[\SensitiveParameter] ?string $password = null) {
        $this->client = RedisConnection::open($host, $port, $password);
    }

    public function getClient()
    {
        return $this->client;
    }
}

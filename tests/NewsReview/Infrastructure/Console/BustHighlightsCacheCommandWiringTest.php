<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Console;

use App\NewsReview\Domain\Cache\HighlightCacheStore;
use App\NewsReview\Infrastructure\Cache\RedisHighlightCacheStore;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BustHighlightsCacheCommandWiringTest extends KernelTestCase
{
    public function test_the_console_offers_the_bust(): void
    {
        $application = new Application(self::bootKernel());

        self::assertTrue($application->has('highlights:cache:bust'));
    }

    public function test_the_cache_is_addressed_through_redis(): void
    {
        self::bootKernel();

        self::assertInstanceOf(RedisHighlightCacheStore::class, self::getContainer()->get(HighlightCacheStore::class));
    }
}

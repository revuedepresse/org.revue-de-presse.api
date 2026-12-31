<?php
declare(strict_types=1);

namespace App\Tests\Healthcheck\Infrastructure\Controller;

use App\Healthcheck\Infrastructure\Controller\StoredDaysHealthcheckController;
use App\NewsReview\Infrastructure\Repository\FilesystemSnapshotReader;
use App\Tests\NewsReview\Infrastructure\Repository\InMemorySnapshotReader;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * @group http
 */
final class StoredDaysHealthcheckControllerTest extends WebTestCase
{
    private static function daysAgo(int $days): string
    {
        return (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Paris')))
            ->modify(sprintf('-%d days', $days))
            ->format('Y-m-d');
    }

    private static function statusFor(array $days): int
    {
        return (new StoredDaysHealthcheckController(new InMemorySnapshotReader($days)))()->getStatusCode();
    }

    public function test_it_is_well_when_a_recent_day_has_posts(): void
    {
        self::assertSame(200, self::statusFor([self::daysAgo(1) => ['statuses' => [['screen_name' => 'a']]]]));
        self::assertSame(200, self::statusFor([self::daysAgo(7) => [['screen_name' => 'a']]]));
    }

    public function test_it_is_not_when_no_recent_day_has_any(): void
    {
        self::assertSame(503, self::statusFor([]));
        self::assertSame(503, self::statusFor([self::daysAgo(1) => ['statuses' => []]]));
        self::assertSame(503, self::statusFor([self::daysAgo(8) => [['screen_name' => 'a']]]));
    }

    public function test_it_is_not_when_the_stored_days_cannot_be_reached(): void
    {
        $reader = new FilesystemSnapshotReader('/nowhere', new NullLogger());

        self::assertSame(503, (new StoredDaysHealthcheckController($reader))()->getStatusCode());
    }

    public function test_anyone_may_ask_and_the_answer_is_never_kept(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/healthcheck/stored-days');

        $response = $client->getResponse();
        self::assertContains($response->getStatusCode(), [200, 503]);
        self::assertSame('[]', $response->getContent());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }
}

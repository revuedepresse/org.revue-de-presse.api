<?php
declare(strict_types=1);

namespace App\Healthcheck\Infrastructure\Controller;

use App\NewsReview\Domain\Snapshot\SnapshotReader;
use App\NewsReview\Domain\Snapshot\SnapshotsUnavailable;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** Whether this release serves the days it has stored. */
final class StoredDaysHealthcheckController
{
    /** A missed collection or two is not an outage of this service. */
    private const DAYS = 7;

    public function __construct(private readonly SnapshotReader $snapshots)
    {
    }

    #[Route('/api/healthcheck/stored-days', name: 'app_healthcheck_stored_days', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        return new JsonResponse([], $this->servesARecentDay() ? 200 : 503, ['Cache-Control' => 'no-store']);
    }

    private function servesARecentDay(): bool
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Paris'));

        try {
            for ($ago = 1; $ago <= self::DAYS; ++$ago) {
                $snapshot = $this->snapshots->read($today->modify(sprintf('-%d days', $ago))->format('Y-m-d'));
                if (($snapshot['statuses'] ?? $snapshot) !== []) {
                    return true;
                }
            }
        } catch (SnapshotsUnavailable) {
            return false;
        }

        return false;
    }
}

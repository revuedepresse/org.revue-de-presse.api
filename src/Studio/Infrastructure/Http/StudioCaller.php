<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Http;

use App\Studio\Domain\StudioRefusal;
use App\Studio\Infrastructure\Database\Accounts;
use App\Studio\Infrastructure\Database\Sessions;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class StudioCaller
{
    public const HEADER = 'X-Studio-Session';

    public function __construct(
        private readonly Sessions $sessions,
        private readonly Accounts $accounts,
        private readonly RateLimiterFactory $readings,
    ) {
    }

    public function did(Request $request): string
    {
        $did = $this->sessions->accountOf((string) $request->headers->get(self::HEADER, ''));
        if ($did === null) {
            throw new StudioRefusal('signed-out', 401);
        }
        if ($this->accounts->isBarred($did)) {
            throw new StudioRefusal('barred', 403);
        }

        return $did;
    }

    /** As did(), for what is then read from Bluesky on that person's behalf. */
    public function didReadingPosts(Request $request): string
    {
        $did = $this->did($request);
        if (!$this->readings->create($did)->consume()->isAccepted()) {
            throw new StudioRefusal('busy', 429);
        }

        return $did;
    }

    /** @return array<string, mixed> */
    public static function bodyOf(Request $request): array
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            throw new StudioRefusal('bad-request');
        }

        return $body;
    }
}

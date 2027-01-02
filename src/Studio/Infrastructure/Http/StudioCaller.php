<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Http;

use App\Studio\Domain\StudioRefusal;
use App\Studio\Infrastructure\Database\Accounts;
use App\Studio\Infrastructure\Database\Sessions;
use Symfony\Component\HttpFoundation\Request;

final class StudioCaller
{
    public const HEADER = 'X-Studio-Session';

    public function __construct(private readonly Sessions $sessions, private readonly Accounts $accounts)
    {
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

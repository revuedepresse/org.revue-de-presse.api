<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Http;

use App\Studio\Domain\StudioRefusal;
use App\Studio\Infrastructure\Database\Accounts;
use App\Studio\Infrastructure\Database\Sessions;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Opens a session for a Bluesky identity the site has just proven.
 */
#[IsGranted('ROLE_MEMBER')]
final class SessionController
{
    private const NO_STORE = ['Cache-Control' => 'no-store'];

    public function __construct(
        private readonly Sessions $sessions,
        private readonly Accounts $accounts,
        private readonly StudioCaller $caller,
        private readonly SiteProof $proof,
    ) {
    }

    #[Route('/api/studio/sessions', name: 'app_studio_session_open', methods: ['POST'])]
    public function open(Request $request): Response
    {
        $body = StudioCaller::bodyOf($request);
        $did = $body['did'] ?? null;
        $handle = $body['handle'] ?? null;
        if (!is_string($did) || preg_match('/\Adid:(?:plc:[a-z2-7]{24}|web:[a-z0-9.-]{1,253})\z/', $did) !== 1
            || !is_string($handle) || preg_match('/\A[a-z0-9.-]{3,253}\z/i', $handle) !== 1) {
            throw new StudioRefusal('bad-request');
        }
        if (!$this->proof->holds($did, $handle, $body['until'] ?? null, $body['proof'] ?? null)) {
            throw new StudioRefusal('bad-request', 403);
        }

        return new JsonResponse(
            ['token' => $this->sessions->open($did, $handle), 'seconds' => Sessions::SECONDS],
            Response::HTTP_CREATED,
            self::NO_STORE,
        );
    }

    #[Route('/api/studio/sessions', name: 'app_studio_session_close', methods: ['DELETE'])]
    public function close(Request $request): Response
    {
        $this->sessions->close((string) $request->headers->get(StudioCaller::HEADER, ''));

        return new Response('', Response::HTTP_NO_CONTENT, self::NO_STORE);
    }

    #[Route('/api/studio/account', name: 'app_studio_account', methods: ['GET'])]
    public function account(Request $request): Response
    {
        $did = $this->caller->did($request);

        return new JsonResponse([
            'did' => $did,
            'handle' => $this->accounts->handleOf($did),
            'tiktok' => $this->accounts->tokensOf($did) !== null,
        ], headers: self::NO_STORE);
    }
}

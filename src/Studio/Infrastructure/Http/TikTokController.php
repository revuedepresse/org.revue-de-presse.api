<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Http;

use App\Studio\Domain\StudioRefusal;
use App\Studio\Infrastructure\TikTok\Connections;
use App\Studio\Infrastructure\TikTok\TikTok;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_MEMBER')]
final class TikTokController
{
    public function __construct(
        private readonly StudioCaller $caller,
        private readonly Connections $connections,
        private readonly TikTok $tiktok,
    ) {
    }

    #[Route('/api/studio/tiktok/connection', name: 'app_studio_tiktok_connect', methods: ['POST'])]
    public function connect(Request $request): Response
    {
        $did = $this->caller->did($request);
        $body = StudioCaller::bodyOf($request);
        foreach (['code', 'verifier', 'redirectUri'] as $name) {
            if (!is_string($body[$name] ?? null) || $body[$name] === '') {
                throw new StudioRefusal('bad-request');
            }
        }
        $this->connections->connect($did, $body['code'], $body['verifier'], $body['redirectUri']);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/studio/tiktok/connection', name: 'app_studio_tiktok_disconnect', methods: ['DELETE'])]
    public function disconnect(Request $request): Response
    {
        return new JsonResponse(['confirmed' => $this->connections->disconnect($this->caller->did($request))], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/studio/tiktok/creator', name: 'app_studio_tiktok_creator', methods: ['GET'])]
    public function creator(Request $request): Response
    {
        $creator = $this->connections->with(
            $this->caller->did($request),
            fn (string $access, string $openId): array => ['account' => $openId, ...$this->tiktok->creator($access)],
        );

        return new JsonResponse($creator, headers: ['Cache-Control' => 'no-store']);
    }
}

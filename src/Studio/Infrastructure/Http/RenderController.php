<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Http;

use App\Studio\Infrastructure\Database\Renders;
use App\Studio\Infrastructure\Media\Videos;
use App\Studio\Infrastructure\Selection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_MEMBER')]
final class RenderController
{
    private const NO_STORE = ['Cache-Control' => 'no-store'];

    public function __construct(
        private readonly StudioCaller $caller,
        private readonly Selection $selection,
        private readonly Renders $renders,
        private readonly Videos $videos,
    ) {
    }

    #[Route('/api/studio/renders', name: 'app_studio_render_ask', methods: ['POST'])]
    public function ask(Request $request): Response
    {
        $did = $this->caller->didReadingPosts($request);
        $body = StudioCaller::bodyOf($request);
        $this->renders->assertRoomFor($did);

        $list = Selection::listNamed($body['list'] ?? null);
        $cards = $this->selection->cards(
            $did,
            $body['day'] ?? null,
            $body['days'] ?? 1,
            $list,
            $body['uris'] ?? null,
            ($body['ownsPictures'] ?? false) === true,
        );
        $id = $this->renders->ask($did, $list->value, (string) $body['day'], (int) ($body['days'] ?? 1), $cards);

        return new JsonResponse($this->told($this->renders->of($did, $id)), Response::HTTP_CREATED, self::NO_STORE);
    }

    #[Route('/api/studio/renders/latest', name: 'app_studio_render_latest', methods: ['GET'])]
    public function latest(Request $request): Response
    {
        $render = $this->renders->latestOf($this->caller->did($request));

        return new JsonResponse(['render' => $render === null ? null : $this->told($render)], headers: self::NO_STORE);
    }

    #[Route('/api/studio/renders/{id}', name: 'app_studio_render', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['GET'])]
    public function one(string $id, Request $request): Response
    {
        return new JsonResponse($this->told($this->renders->of($this->caller->did($request), $id)), headers: self::NO_STORE);
    }

    /**
     * @param array<string, mixed> $render
     * @return array<string, mixed>
     */
    private function told(array $render): array
    {
        $isReady = $render['state'] === 'ready' && $render['video_token'] !== null;

        return [
            'id' => $render['id'],
            'state' => $render['state'],
            'place' => $this->renders->placeOf($render),
            'list' => $render['list'],
            'day' => $render['day'],
            'video' => $isReady ? $this->videos->url((string) $render['video_token']) : null,
            'endsAt' => $isReady ? (int) $render['ends_at'] : null,
        ];
    }
}

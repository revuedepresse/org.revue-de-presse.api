<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Http;

use App\Studio\Domain\Choices;
use App\Studio\Domain\StudioRefusal;
use App\Studio\Infrastructure\Database\Publications;
use App\Studio\Infrastructure\Publisher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_MEMBER')]
#[Route('/api/studio/publications')]
final class PublicationController
{
    private const NO_STORE = ['Cache-Control' => 'no-store'];

    public function __construct(
        private readonly StudioCaller $caller,
        private readonly Publisher $publisher,
        private readonly Publications $publications,
    ) {
    }

    #[Route('', name: 'app_studio_publication_ask', methods: ['POST'])]
    public function ask(Request $request): Response
    {
        $did = $this->caller->did($request);
        $body = StudioCaller::bodyOf($request);
        $zone = $body['zone'] ?? 'Europe/Paris';
        if (!is_string($body['renderId'] ?? null) || !is_string($body['account'] ?? null) || !is_string($zone) || !in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            throw new StudioRefusal('bad-request');
        }
        $at = ($body['at'] ?? null) === null ? null : self::momentOf($body['at']);
        $id = $this->publisher->ask($did, $body['renderId'], $body['account'], Choices::from($body), $at, $zone);

        return new JsonResponse(self::told($this->publications->of($did, $id)), Response::HTTP_CREATED, self::NO_STORE);
    }

    #[Route('', name: 'app_studio_publications', methods: ['GET'])]
    public function all(Request $request): Response
    {
        return new JsonResponse(
            ['publications' => array_map(self::told(...), $this->publications->allOf($this->caller->did($request)))],
            headers: self::NO_STORE,
        );
    }

    /** Reads the post again, and asks TikTok first when it is on its way. */
    #[Route('/{id}', name: 'app_studio_publication', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['GET'])]
    public function one(string $id, Request $request): Response
    {
        $did = $this->caller->did($request);
        $publication = $this->publications->of($did, $id);
        if ($publication['state'] === 'processing') {
            $this->publisher->follow($publication);
            $publication = $this->publications->of($did, $id);
        }

        return new JsonResponse(self::told($publication), headers: self::NO_STORE);
    }

    #[Route('/{id}', name: 'app_studio_publication_move', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['PATCH'])]
    public function move(string $id, Request $request): Response
    {
        $did = $this->caller->did($request);
        $this->publisher->move($did, $id, self::momentOf(StudioCaller::bodyOf($request)['at'] ?? null));

        return new JsonResponse(self::told($this->publications->of($did, $id)), headers: self::NO_STORE);
    }

    #[Route('/{id}', name: 'app_studio_publication_cancel', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['DELETE'])]
    public function cancel(string $id, Request $request): Response
    {
        $this->publisher->cancel($this->caller->did($request), $id);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private static function momentOf(mixed $at): int
    {
        return is_int($at) ? $at : throw new StudioRefusal('bad-time');
    }

    /**
     * @param array<string, mixed> $publication
     * @return array<string, mixed>
     */
    private static function told(array $publication): array
    {
        $choices = json_decode((string) $publication['choices'], true);

        return [
            'id' => $publication['id'],
            'state' => $publication['state'],
            'reason' => $publication['reason'],
            'scheduled' => (int) $publication['immediate'] === 0,
            'dueAt' => (int) $publication['due_at'],
            'zone' => $publication['zone'],
            'description' => $choices['description'] ?? '',
            'privacyLevel' => $choices['privacyLevel'] ?? null,
            'postId' => $publication['post_id'],
        ];
    }
}

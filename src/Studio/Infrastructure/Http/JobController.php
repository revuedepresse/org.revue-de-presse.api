<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Http;

use App\Studio\Infrastructure\Database\Renders;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Where the worker that makes the videos takes its work and hands it back.
 */
#[IsGranted('ROLE_STUDIO_WORKER')]
#[Route('/api/studio/jobs')]
final class JobController
{
    private const CLAIM = 'X-Studio-Claim';

    public function __construct(private readonly Renders $renders)
    {
    }

    #[Route('/claim', name: 'app_studio_job_claim', methods: ['POST'])]
    public function claim(): Response
    {
        $job = $this->renders->claim();

        return $job === null
            ? new Response('', Response::HTTP_NO_CONTENT)
            : new JsonResponse($job, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/{id}/video', name: 'app_studio_job_video', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['PUT'])]
    public function deliver(string $id, Request $request): Response
    {
        $bytes = $request->headers->get('Content-Length');
        $this->renders->deliver($id, (string) $request->headers->get(self::CLAIM, ''), $request->getContent(true), is_string($bytes) && ctype_digit($bytes) ? (int) $bytes : null);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/{id}/failure', name: 'app_studio_job_failure', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['POST'])]
    public function fail(string $id, Request $request): Response
    {
        $this->renders->fail($id, (string) $request->headers->get(self::CLAIM, ''));

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}

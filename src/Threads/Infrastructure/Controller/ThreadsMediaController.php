<?php
declare(strict_types=1);

namespace App\Threads\Infrastructure\Controller;

use App\Threads\Infrastructure\Media\FilesystemMediaOffers;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves a file to whoever holds its token.
 *
 * Meta's fetcher arrives unauthenticated, from an address that cannot be
 * known in advance, so the token is the whole of the access control. Every
 * failure answers 404 alike: a distinct 403 or 410 would confirm that a
 * token had once existed.
 */
final class ThreadsMediaController
{
    public function __construct(private readonly FilesystemMediaOffers $offers)
    {
    }

    #[Route(
        '/api/threads/media/{token}',
        name: 'app_threads_media',
        requirements: ['token' => '[A-Za-z0-9_-]{32,64}'],
        methods: ['GET', 'HEAD'],
    )]
    public function __invoke(string $token, Request $request): Response
    {
        $offer = $this->offers->find($token);
        if ($offer === null) {
            return $this->notFound();
        }

        if ($offer->hasExpired(new \DateTimeImmutable('now'))) {
            $this->offers->withdraw($token);

            return $this->notFound();
        }

        $path = $this->offers->payloadPath($token);
        if (!is_file($path)) {
            return $this->notFound();
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $offer->contentType);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $token);
        // Range matters: a fetcher that cannot resume a large file gives up on it.
        $response->setAutoLastModified();
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->prepare($request);

        return $response;
    }

    private function notFound(): Response
    {
        return new Response('', Response::HTTP_NOT_FOUND, [
            'Cache-Control' => 'no-store',
            'X-Robots-Tag'  => 'noindex, nofollow',
        ]);
    }
}

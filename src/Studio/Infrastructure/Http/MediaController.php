<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Http;

use App\Studio\Infrastructure\Database\Renders;
use App\Studio\Infrastructure\Media\Videos;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves a video to whoever holds its name: the page that previews it, and
 * TikTok, which fetches it unauthenticated.
 */
final class MediaController
{
    public function __construct(private readonly Renders $renders, private readonly Videos $videos)
    {
    }

    #[Route('/api/studio/media/{token}.mp4', name: 'app_studio_media', requirements: ['token' => '[0-9a-f]{48}'], methods: ['GET', 'HEAD'])]
    public function __invoke(string $token, Request $request): Response
    {
        $headers = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        if (!$this->renders->isServed($token) || !is_file($this->videos->path($token))) {
            return new Response('', Response::HTTP_NOT_FOUND, $headers);
        }

        $response = new BinaryFileResponse($this->videos->path($token), 200, $headers, false);
        $response->headers->set('Content-Type', 'video/mp4');
        $response->headers->set('Cross-Origin-Resource-Policy', 'cross-origin');
        $response->prepare($request);

        return $response;
    }
}

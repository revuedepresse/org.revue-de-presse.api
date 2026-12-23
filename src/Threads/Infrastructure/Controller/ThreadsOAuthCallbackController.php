<?php
declare(strict_types=1);

namespace App\Threads\Infrastructure\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Landing page for the Threads OAuth `redirect_uri`.
 *
 * The template renders nothing from the request: the browser reads the
 * callback URL from its own address bar, so neither the `code` nor the
 * `state` appears in the response.
 */
final class ThreadsOAuthCallbackController
{
    public function __construct(private readonly Environment $twig)
    {
    }

    #[Route('/api/threads/oauth/callback', name: 'app_threads_oauth_callback', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $code             = $this->stringOrNull($request->query->get('code'));
        $state            = $this->stringOrNull($request->query->get('state'));
        $error            = $this->stringOrNull($request->query->get('error'));
        $errorReason      = $this->stringOrNull($request->query->get('error_reason'));
        $errorDescription = $this->stringOrNull($request->query->get('error_description'));

        if ($error !== null) {
            $detail = implode(': ', array_filter([$error, $errorReason, $errorDescription]));

            return $this->problemJson('Threads OAuth error', $detail);
        }

        if ($code === null || $state === null) {
            return $this->problemJson(
                'Missing OAuth parameters',
                'Both `code` and `state` query parameters are required on the Threads OAuth callback.',
            );
        }

        return new Response(
            $this->twig->render('threads/oauth-callback.html.twig'),
            Response::HTTP_OK,
            [
                'Content-Type'  => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
            ],
        );
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }

    private function problemJson(string $title, string $detail): JsonResponse
    {
        return new JsonResponse(
            [
                'type'   => 'about:blank',
                'title'  => $title,
                'status' => Response::HTTP_BAD_REQUEST,
                'detail' => $detail,
            ],
            Response::HTTP_BAD_REQUEST,
            [
                'Content-Type'  => 'application/problem+json',
                'Cache-Control' => 'no-store',
            ],
        );
    }
}

<?php
declare(strict_types=1);

namespace App\Threads\Infrastructure\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public landing page for the Threads OAuth `redirect_uri`. Confirms the
 * grant and offers the callback URL for copying, so the maintainer can paste
 * it into the bootstrap CLI that performs the actual exchange.
 *
 * Mirrors TikTokOAuthCallbackController. The `code` itself is never rendered
 * in full, all rendered values are HTML-escaped, the page sets
 * `Cache-Control: no-store`, and missing or invalid parameters return
 * RFC 7807 problem+json.
 */
final class ThreadsOAuthCallbackController
{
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

        // Threads appends "#_" to the redirect. A fragment never reaches the
        // server, so the code below is already clean; the page says so because
        // the address bar still shows it to whoever copies from there.
        $html = $this->renderCallbackHtml($code, $request->getUri());

        return new Response($html, Response::HTTP_OK, [
            'Content-Type'  => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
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

    private function renderCallbackHtml(string $code, string $fullUrl): string
    {
        $urlEsc = htmlspecialchars($fullUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // The code is shown only as its first characters: enough to tell two
        // authorizations apart, not enough to be useful to a shoulder or a
        // screen recording.
        $hintEsc = htmlspecialchars(mb_substr($code, 0, 6), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Threads authorization granted</title>
  <meta name="robots" content="noindex" />
  <style>
    :root { color-scheme: light dark; }
    * { box-sizing: border-box; }
    body {
      font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
      display: grid; place-items: center; min-height: 100svh; margin: 0;
      padding: 1.5rem; background: #f6f7f9; color: #15202b;
    }
    main {
      background: #fff; border-radius: 14px; padding: 2.25rem 2rem;
      box-shadow: 0 1px 2px rgba(0,0,0,.06), 0 8px 28px rgba(0,0,0,.08);
      max-width: 30rem; width: 100%; text-align: center;
    }
    .mark {
      width: 3rem; height: 3rem; border-radius: 50%; margin: 0 auto 1.25rem;
      background: #006663; display: grid; place-items: center;
    }
    .mark svg { width: 1.5rem; height: 1.5rem; stroke: #fff; fill: none; stroke-width: 2.5; }
    h1 { font-size: 1.3rem; margin: 0 0 .5rem; letter-spacing: -.01em; }
    p { margin: 0 0 1.25rem; color: #4a5560; line-height: 1.5; font-size: .95rem; }
    button {
      font: inherit; font-weight: 600; cursor: pointer; width: 100%;
      padding: .8rem 1rem; border-radius: 9px; border: 0;
      background: #006663; color: #fff; transition: background .15s;
    }
    button:hover { background: #00807c; }
    button:focus-visible { outline: 3px solid #00cdc7; outline-offset: 2px; }
    .ref { font-size: .8rem; color: #71808e; margin: 1rem 0 0; }
    code { font-family: ui-monospace, "SF Mono", Menlo, monospace; }
    @media (prefers-color-scheme: dark) {
      body { background: #11161b; color: #e8edf2; }
      main { background: #1a2129; box-shadow: none; }
      p { color: #9fb0bf; }
      .ref { color: #71808e; }
    }
  </style>
</head>
<body>
  <main>
    <div class="mark" aria-hidden="true">
      <svg viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </div>
    <h1>Authorization granted</h1>
    <p>The Threads account approved this application. Copy the link below and
       paste it back where the authorization was started.</p>
    <button type="button" id="copy" data-url="{$urlEsc}">Copy the callback link</button>
    <p class="ref" id="status" role="status">Request <code>{$hintEsc}…</code> &middot; single-use, valid one hour</p>
  </main>
  <script>
    const button = document.getElementById('copy');
    const status = document.getElementById('status');
    const original = status.textContent;

    button.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(button.dataset.url);
        button.textContent = 'Copied';
        status.textContent = 'The link is on your clipboard.';
      } catch {
        // A clipboard a browser refuses is not a dead end: offer the value.
        button.textContent = 'Copy failed — press to select';
        status.textContent = original;
        const field = document.createElement('input');
        field.value = button.dataset.url;
        field.readOnly = true;
        field.style.cssText = 'width:100%;margin-top:1rem;padding:.6rem;font-family:ui-monospace,monospace;font-size:.8rem';
        button.after(field);
        field.select();
      }

      setTimeout(() => { button.textContent = 'Copy the callback link'; }, 4000);
    });
  </script>
</body>
</html>
HTML;
    }
}

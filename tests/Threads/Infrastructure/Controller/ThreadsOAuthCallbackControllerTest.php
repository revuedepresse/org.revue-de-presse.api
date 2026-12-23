<?php
declare(strict_types=1);

namespace App\Tests\Threads\Infrastructure\Controller;

use App\Threads\Infrastructure\Controller\ThreadsOAuthCallbackController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ThreadsOAuthCallbackControllerTest extends TestCase
{
    private const CODE = 'AQIUGjwDAQgBtsNDXbnCgdjdK0p0123456789abcdef';

    private function land(array $query): Response
    {
        return (new ThreadsOAuthCallbackController())(
            Request::create('https://api.example.org/api/threads/oauth/callback', 'GET', $query),
        );
    }

    #[Test]
    public function it_confirms_the_grant(): void
    {
        $response = $this->land(['code' => self::CODE, 'state' => 'st4te']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('Authorization granted', (string) $response->getContent());
    }

    /**
     * The copy button has to carry the whole callback URL, and that URL
     * contains the code: it cannot be stripped without breaking the exchange.
     * What the page can do is keep it out of anything a camera would read.
     */
    #[Test]
    public function it_keeps_the_code_out_of_the_visible_page(): void
    {
        $content = (string) $this->land(['code' => self::CODE, 'state' => 'st4te'])->getContent();
        $visible = strip_tags($content);

        self::assertStringNotContainsString(self::CODE, $visible);
        self::assertStringContainsString(substr(self::CODE, 0, 6), $visible);
        self::assertStringContainsString(self::CODE, $content, 'the copy button still carries the URL');
    }

    #[Test]
    public function it_offers_the_callback_url_for_copying(): void
    {
        $content = (string) $this->land(['code' => self::CODE, 'state' => 'st4te'])->getContent();

        self::assertStringContainsString('Copy the callback link', $content);
        self::assertStringNotContainsString('<textarea', $content);
    }

    #[Test]
    public function it_escapes_what_it_puts_in_the_page(): void
    {
        $content = (string) $this->land([
            'code'  => '"><script>alert(1)</script>',
            'state' => 'st4te',
        ])->getContent();

        self::assertStringNotContainsString('<script>alert(1)', $content);
    }

    #[Test]
    public function it_reports_an_oauth_error_as_a_problem(): void
    {
        $response = $this->land(['error' => 'access_denied', 'error_reason' => 'user_denied']);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('problem+json', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('access_denied', (string) $response->getContent());
    }

    #[Test]
    public function it_refuses_a_callback_that_carries_no_code(): void
    {
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->land(['state' => 'st4te'])->getStatusCode());
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->land(['code' => self::CODE])->getStatusCode());
    }
}

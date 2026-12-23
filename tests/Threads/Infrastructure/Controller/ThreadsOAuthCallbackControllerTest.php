<?php
declare(strict_types=1);

namespace App\Tests\Threads\Infrastructure\Controller;

use App\Threads\Infrastructure\Controller\ThreadsOAuthCallbackController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class ThreadsOAuthCallbackControllerTest extends TestCase
{
    private const CODE = 'AQIUGjwDAQgBtsNDXbnCgdjdK0p0123456789abcdef';

    private static function twig(): Environment
    {
        return new Environment(new FilesystemLoader(__DIR__ . '/../../../../templates'));
    }

    private function land(array $query): Response
    {
        return (new ThreadsOAuthCallbackController(self::twig()))(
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

    #[Test]
    public function it_renders_neither_the_code_nor_the_state(): void
    {
        $content = (string) $this->land(['code' => self::CODE, 'state' => 'st4teV4lue'])->getContent();

        self::assertStringNotContainsString(self::CODE, $content);
        self::assertStringNotContainsString(substr(self::CODE, 0, 8), $content);
        self::assertStringNotContainsString('st4teV4lue', $content);
    }

    #[Test]
    public function it_renders_nothing_that_came_from_the_request(): void
    {
        $content = (string) $this->land([
            'code'  => 'MARKER-ONE-aaaaaaaaaaaaaaaa',
            'state' => 'MARKER-TWO',
        ])->getContent();

        self::assertStringNotContainsString('MARKER', $content);
    }

    #[Test]
    public function it_offers_the_callback_url_for_copying(): void
    {
        $content = (string) $this->land(['code' => self::CODE, 'state' => 'st4te'])->getContent();

        self::assertStringContainsString('Copy the callback link', $content);
        self::assertStringNotContainsString('<textarea', $content);
        self::assertStringContainsString('location.href', $content, 'the copy reads the address bar');
    }

    #[Test]
    public function it_cannot_be_made_to_render_an_injection(): void
    {
        $content = (string) $this->land([
            'code'  => '"><script>alert(1)</script>aaaaaaaa',
            'state' => '"><img onerror=alert(2)>',
        ])->getContent();

        self::assertStringNotContainsString('alert(1)', $content);
        self::assertStringNotContainsString('alert(2)', $content);
        self::assertStringNotContainsString('onerror', $content);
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

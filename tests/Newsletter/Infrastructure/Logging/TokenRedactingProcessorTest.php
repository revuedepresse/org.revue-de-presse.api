<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Logging;

use App\Newsletter\Infrastructure\Logging\TokenRedactingProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class TokenRedactingProcessorTest extends TestCase
{
    private TokenRedactingProcessor $processor;

    protected function setUp(): void
    {
        $this->processor = new TokenRedactingProcessor();
    }

    private function makeRecord(array $context): LogRecord
    {
        return new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: 'newsletter',
            level: Level::Info,
            message: 'test',
            context: $context,
        );
    }

    public function test_redacts_confirm_token_in_request_uri(): void
    {
        $token = str_repeat('A', 43);
        $record = $this->makeRecord(['request_uri' => "/newsletter/confirm/{$token}"]);
        $result = ($this->processor)($record);
        self::assertSame('/newsletter/confirm/<redacted>', $result->context['request_uri']);
    }

    public function test_redacts_unsubscribe_token_in_request_uri(): void
    {
        $token = str_repeat('B', 43);
        $record = $this->makeRecord(['request_uri' => "/newsletter/unsubscribe/{$token}"]);
        $result = ($this->processor)($record);
        self::assertSame('/newsletter/unsubscribe/<redacted>', $result->context['request_uri']);
    }

    public function test_redacts_token_context_key(): void
    {
        $record = $this->makeRecord(['token' => 'super-secret-token-value']);
        $result = ($this->processor)($record);
        self::assertSame('<redacted>', $result->context['token']);
    }

    public function test_redacts_what_the_router_logs_about_a_request(): void
    {
        $token = str_repeat('C', 43);
        $result = ($this->processor)($this->makeRecord([
            'route_parameters' => ['_route' => 'newsletter_confirm', 'token' => $token],
            'request_uri' => "https://api.example.org/newsletter/confirm/{$token}?and={$token}",
        ]));

        self::assertSame(['_route' => 'newsletter_confirm', 'token' => '<redacted>'], $result->context['route_parameters']);
        self::assertSame('https://api.example.org/newsletter/confirm/<redacted>?and=<redacted>', $result->context['request_uri']);
    }

    public function test_redacts_the_message_and_the_exception_that_name_a_token(): void
    {
        $path = '/api/threads/media/' . str_repeat('d', 43);
        $error = new \RuntimeException('failed', 0, new \LogicException("No route found for GET $path"));
        $record = $this->makeRecord(['exception' => $error])->with(message: "Uncaught: GET $path");
        $result = ($this->processor)($record);

        self::assertSame('Uncaught: GET /api/threads/media/<redacted>', $result->message);
        self::assertStringNotContainsString($path, json_encode($result->context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        self::assertSame(\RuntimeException::class, $result->context['exception']['class']);
    }

    public function test_an_exception_without_a_token_is_passed_whole(): void
    {
        $error = new \RuntimeException('failed');

        self::assertSame($error, ($this->processor)($this->makeRecord(['exception' => $error]))->context['exception']);
    }

    public function test_leaves_uri_without_token_unchanged(): void
    {
        $record = $this->makeRecord(['request_uri' => '/newsletter/confirm']);
        $result = ($this->processor)($record);
        self::assertSame('/newsletter/confirm', $result->context['request_uri']);
    }

    public function test_passes_through_record_without_sensitive_keys(): void
    {
        $record = $this->makeRecord(['user' => 'alice', 'action' => 'subscribe']);
        $result = ($this->processor)($record);
        self::assertSame('alice', $result->context['user']);
        self::assertSame('subscribe', $result->context['action']);
    }
}

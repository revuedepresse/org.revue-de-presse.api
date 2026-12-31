<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Logging;

use Monolog\LogRecord;

/** Takes one-time tokens out of every record, wherever they appear in it. */
final class TokenRedactingProcessor
{
    private const REDACTED = '<redacted>';

    private const IN_TEXT = [
        '#(/(?:confirm|unsubscribe|threads/media)/)[^/?&\#\s"\'<>]+#' => '$1' . self::REDACTED,
        '#([?&](?:and|token|code|access_token|refresh_token|client_secret)=)[^&\#\s"\'<>]+#i' => '$1' . self::REDACTED,
    ];

    private const SECRET_KEYS = ['token', 'access_token', 'refresh_token', 'client_secret'];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::text($record->message),
            context: self::values($record->context),
            extra: self::values($record->extra),
        );
    }

    private static function text(string $text): string
    {
        return preg_replace(array_keys(self::IN_TEXT), array_values(self::IN_TEXT), $text) ?? self::REDACTED;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private static function values(array $values): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = match (true) {
                is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true) => self::REDACTED,
                is_string($value) => self::text($value),
                is_array($value) => self::values($value),
                $value instanceof \Throwable => self::throwable($value),
                default => $value,
            };
        }

        return $values;
    }

    /**
     * The exception itself, unless a message in its chain names a token.
     *
     * @return \Throwable|array<string, mixed>
     */
    private static function throwable(\Throwable $error): \Throwable|array
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if (self::text($e->getMessage()) !== $e->getMessage()) {
                return self::summary($error);
            }
        }

        return $error;
    }

    /** @return array<string, mixed> */
    private static function summary(\Throwable $error): array
    {
        $previous = $error->getPrevious();

        return [
            'class' => $error::class,
            'message' => self::text($error->getMessage()),
            'code' => $error->getCode(),
            'file' => $error->getFile() . ':' . $error->getLine(),
            'previous' => $previous === null ? null : self::summary($previous),
        ];
    }
}

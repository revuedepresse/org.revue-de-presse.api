<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Publication;

/**
 * A value inside a stored record. A map is the balanced tree Prolog's
 * library(assoc) writes: t(Key, Value, Balance, Left, Right), and t when empty.
 */
final readonly class StoredTerm
{
    private function __construct(private string $source)
    {
    }

    /** The value of the first node bearing this key, wherever it stands. */
    public static function firstNamed(string $record, string $key): ?self
    {
        $at = strpos($record, sprintf('t(%s,', $key));
        if ($at === false) {
            return null;
        }

        $value = self::arguments($record, $at + 2, 2)[1] ?? null;

        return $value === null ? null : new self($value);
    }

    public function get(string $key): ?self
    {
        $nodes = [$this->source];
        while (($node = array_pop($nodes)) !== null) {
            if (!str_starts_with($node, 't(')) {
                continue;
            }
            $parts = self::arguments($node, 2, 5);
            if (count($parts) < 2) {
                continue;
            }
            if ($parts[0] === $key) {
                return new self($parts[1]);
            }
            array_push($nodes, ...array_slice($parts, 3));
        }

        return null;
    }

    /** A string exactly as stored, escapes and all; null for anything else. */
    public function text(): ?string
    {
        return preg_match('/\A"(.*)"\z/s', $this->source, $quoted) === 1 ? $quoted[1] : null;
    }

    /**
     * The first arguments of a compound term, read from just after its opening
     * parenthesis.
     *
     * @return list<string>
     */
    private static function arguments(string $source, int $from, int $limit): array
    {
        $arguments = [];
        $start = $from;
        $depth = 0;
        $quote = null;
        $length = strlen($source);

        for ($at = $from; $at < $length; $at++) {
            $character = $source[$at];

            if ($quote !== null) {
                if ($character === '\\') {
                    // \xa0\ and \240\ close with a backslash of their own.
                    $at += preg_match('/\G\\\\(?:x[0-9a-fA-F]+|[0-7]+)\\\\/', $source, $escape, 0, $at) === 1
                        ? strlen($escape[0]) - 1
                        : 1;
                } elseif ($character === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif ($character === '(' || $character === '[' || $character === '{') {
                $depth++;
            } elseif ($depth > 0 && ($character === ')' || $character === ']' || $character === '}')) {
                $depth--;
            } elseif ($depth === 0 && ($character === ',' || $character === ')')) {
                $arguments[] = trim(substr($source, $start, $at - $start));
                $start = $at + 1;
                if ($character === ')' || count($arguments) === $limit) {
                    break;
                }
            }
        }

        return $arguments;
    }
}

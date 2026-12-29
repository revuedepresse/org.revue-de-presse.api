<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Publication;

/**
 * The article a post points at through its link card: Bluesky's
 * `app.bsky.embed.external`.
 *
 * Read out of the record the collector stored, which is a Prolog term and not
 * JSON, so it is matched rather than parsed. Two shapes answer to `external`:
 * a card, whose value is a subtree holding `uri` and usually `title`, and the
 * bare `null` the US collector writes for a post that has none. Only the
 * first is a card, and only an http(s) address is one — the `at://` that
 * follows an empty key is the post's own.
 *
 * The title is handed back exactly as stored, escapes and all: `text` travels
 * the same way, and each consumer already cleans what it renders.
 */
final readonly class LinkCard
{
    public function __construct(
        public string $url,
        public ?string $title,
    ) {
    }

    public static function fromStoredRecord(string $record): ?self
    {
        if ($record === '') {
            return null;
        }

        if (preg_match('/t\(external,t\(.*?t\(uri,"(https?:\/\/[^"]+)"/s', $record, $address) !== 1) {
            return null;
        }

        $title = preg_match('/t\(external,t\(title,"((?:[^"\\\\]|\\\\.)*)"/s', $record, $titled) === 1
            ? $titled[1]
            : null;

        return new self($address[1], $title === '' ? null : $title);
    }

    /**
     * The site the card points at, as a reader would name it: no scheme, no
     * `www.`. What a link card shows under its title, and the only way to see
     * where a link goes when the shown text is the article's title.
     */
    public function host(): ?string
    {
        $host = parse_url($this->url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        return preg_replace('/^www\\./', '', $host);
    }
}

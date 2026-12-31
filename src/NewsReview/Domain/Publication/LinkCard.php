<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Publication;

/**
 * The article a post points at through its link card: Bluesky's
 * `app.bsky.embed.external`.
 *
 * Read out of the record the collector stored, which is a Prolog term and not
 * JSON. Only the post's own embed is read, or the media beside a quoted post:
 * the card of the quoted post is not this post's. Two shapes answer to
 * `external`: a card, whose value is a subtree holding `uri` and usually `title`, and the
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
        $embed = StoredTerm::firstNamed($record, 'embed');
        $card = $embed?->get('external') ?? $embed?->get('media')?->get('external');
        $address = $card?->get('uri')?->text();

        if ($address === null || !self::isPlainWebAddress($address)) {
            return null;
        }

        $title = $card->get('title')?->text();

        return new self($address, $title === '' ? null : $title);
    }

    /** One a browser and parse_url() read alike, so the site shown is the site opened. */
    private static function isPlainWebAddress(string $address): bool
    {
        return preg_match('#\Ahttps?://[^/?\#@\\\\\s\x00-\x1F\x7F]+(?:[/?\#][^\\\\\s\x00-\x1F\x7F]*)?\z#i', $address) === 1;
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

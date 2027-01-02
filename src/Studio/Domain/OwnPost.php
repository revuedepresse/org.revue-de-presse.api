<?php
declare(strict_types=1);

namespace App\Studio\Domain;

/**
 * A Bluesky post as its own author's material: what it says and points at,
 * never what the post it quotes says.
 */
final readonly class OwnPost
{
    private const REFUSED_LABELS = ['porn', 'sexual', 'nudity', 'graphic-media', 'gore', '!hide', '!warn', '!takedown', '!suspend'];
    private const ENDINGS = 'com|org|net|fr|eu|info|io|app|social|news|press|media|blog|tv|uk|ca|be|ch|coop|gov|edu';
    private const PICTURES = 'https://cdn.bsky.app/img/';

    /**
     * @param list<string> $refers posts it quotes or answers
     * @param list<string> $links
     * @param list<array{url: string, alt: string}> $pictures
     */
    private function __construct(
        public string $uri,
        public string $cid,
        public string $did,
        public string $handle,
        public string $name,
        public string $text,
        public \DateTimeImmutable $at,
        public array $refers,
        public array $links,
        public array $pictures,
        public bool $isRefused,
    ) {
    }

    /** @param array<mixed> $view a post as Bluesky's public API describes it */
    public static function fromView(array $view): ?self
    {
        $record = $view['record'] ?? null;
        $author = $view['author'] ?? null;
        if (!is_array($record) || !is_array($author) || !is_string($view['uri'] ?? null)
            || !is_string($view['cid'] ?? null) || !is_string($author['did'] ?? null)
            || !is_string($record['createdAt'] ?? null)) {
            return null;
        }
        try {
            $at = new \DateTimeImmutable($record['createdAt']);
        } catch (\Exception) {
            return null;
        }

        $text = is_string($record['text'] ?? null) ? $record['text'] : '';
        $embed = is_array($record['embed'] ?? null) ? $record['embed'] : [];
        $shown = is_array($view['embed'] ?? null) ? $view['embed'] : [];
        $handle = (string) ($author['handle'] ?? '');
        $name = self::withoutAddresses((string) ($author['displayName'] ?? ''));

        return new self(
            $view['uri'],
            $view['cid'],
            $author['did'],
            $handle,
            $name === '' ? $handle : $name,
            self::withoutLinks($text, $record['facets'] ?? null),
            $at,
            self::strings([
                $embed['record']['uri'] ?? null,
                $embed['record']['record']['uri'] ?? null,
                $record['reply']['parent']['uri'] ?? null,
                $record['reply']['root']['uri'] ?? null,
            ]),
            self::strings([
                $embed['external']['uri'] ?? null,
                $embed['media']['external']['uri'] ?? null,
                ...array_column(self::linkFacets($record['facets'] ?? null), 'uri'),
            ]),
            self::picturesIn($shown),
            self::isLabelled($view, $record),
        );
    }

    /** @return list<string> */
    private static function strings(array $values): array
    {
        return array_values(array_unique(array_filter($values, static fn (mixed $value): bool => is_string($value) && $value !== '')));
    }

    /** @return list<array{uri: string, start: int, end: int}> */
    private static function linkFacets(mixed $facets): array
    {
        $found = [];
        foreach (is_array($facets) ? $facets : [] as $facet) {
            foreach (is_array($facet['features'] ?? null) ? $facet['features'] : [] as $feature) {
                if (is_string($feature['uri'] ?? null)) {
                    $found[] = [
                        'uri' => $feature['uri'],
                        'start' => (int) ($facet['index']['byteStart'] ?? 0),
                        'end' => (int) ($facet['index']['byteEnd'] ?? 0),
                    ];
                }
            }
        }

        return $found;
    }

    /** Facets count in bytes, which is also how PHP cuts a string. */
    private static function withoutLinks(string $text, mixed $facets): string
    {
        $links = self::linkFacets($facets);
        usort($links, static fn (array $a, array $b): int => $b['start'] <=> $a['start']);
        $left = $text;
        foreach ($links as $link) {
            if ($link['start'] < 0 || $link['end'] <= $link['start'] || $link['end'] > strlen($left)) {
                continue;
            }
            $cut = substr_replace($left, '', $link['start'], $link['end'] - $link['start']);
            if (mb_check_encoding($cut, 'UTF-8')) {
                $left = $cut;
            }
        }

        return self::withoutAddresses($left);
    }

    /** TikTok refuses web addresses in a video, and a handle reads as one. */
    private static function withoutAddresses(string $text): string
    {
        $left = (string) preg_replace('#https?://\S+#iu', '', $text);
        $left = (string) preg_replace('/@([a-z0-9-]+)(?:\.[a-z0-9-]+)+/iu', '@$1', $left);
        $left = (string) preg_replace('#(?<![\w@.-])(?:[a-z0-9-]+\.)+[a-z]{2,}/\S*#iu', '', $left);
        $left = (string) preg_replace('#(?<![\w@.-])(?:www\.)?(?:[a-z0-9-]+\.)+(?:' . self::ENDINGS . ')(?![\w-]|\.\w)#iu', '', $left);
        $left = (string) preg_replace('/[ \t]+/u', ' ', $left);

        return trim((string) preg_replace('/ ?\n ?(?:\n ?)+/u', "\n\n", $left));
    }

    /** @return list<array{url: string, alt: string}> */
    private static function picturesIn(array $embed): array
    {
        $images = $embed['images'] ?? $embed['media']['images'] ?? [];
        $pictures = [];
        foreach (is_array($images) ? $images : [] as $image) {
            $url = $image['fullsize'] ?? null;
            if (is_string($url) && str_starts_with($url, self::PICTURES)) {
                $pictures[] = ['url' => $url, 'alt' => (string) ($image['alt'] ?? '')];
            }
        }

        return $pictures;
    }

    private static function isLabelled(array $view, array $record): bool
    {
        $labels = [
            ...(is_array($view['labels'] ?? null) ? $view['labels'] : []),
            ...(is_array($record['labels']['values'] ?? null) ? $record['labels']['values'] : []),
        ];

        return array_intersect(array_column($labels, 'val'), self::REFUSED_LABELS) !== [];
    }
}

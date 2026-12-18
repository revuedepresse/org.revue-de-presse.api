<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Snapshot;

final class TruncatedLinkExpander
{
    private const CUT_ADDRESS = '~(?:https?://)?[\w.-]+\.[a-z]{2,}/[^\s]*?(?:\.\.\.|\x{2026})~iu';

    /**
     * @param list<string> $links the addresses the post's facets carry, in full
     */
    public function expand(string $text, array $links): string
    {
        if ($links === []) {
            return $text;
        }

        return (string) preg_replace_callback(
            self::CUT_ADDRESS,
            function (array $match) use ($links): string {
                $whole = $this->wholeAddressFor($match[0], $links);

                return $whole ?? $match[0];
            },
            $text,
        );
    }

    /**
     * @param list<string> $links
     */
    private function wholeAddressFor(string $cut, array $links): ?string
    {
        $prefix = preg_replace('~(?:\.\.\.|\x{2026})$~u', '', $cut);
        if (!is_string($prefix) || $prefix === '') {
            return null;
        }

        foreach ($links as $link) {
            foreach ($this->spellings($link) as $spelling) {
                if (str_starts_with($spelling, $this->withoutScheme($prefix))) {
                    return $link;
                }
            }
        }

        return null;
    }

    /**
     * The cut form is the author's client's display spelling, which drops the
     * scheme and sometimes the `www.`; the facet keeps the address whole.
     *
     * @return list<string>
     */
    private function spellings(string $link): array
    {
        $bare = $this->withoutScheme($link);
        $spellings = [$bare];
        if (str_starts_with($bare, 'www.')) {
            $spellings[] = substr($bare, 4);
        }

        return $spellings;
    }

    private function withoutScheme(string $address): string
    {
        return (string) preg_replace('~^https?://~i', '', $address);
    }
}

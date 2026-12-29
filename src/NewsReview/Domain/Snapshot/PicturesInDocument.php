<?php

declare(strict_types=1);

namespace App\NewsReview\Domain\Snapshot;

/**
 * The pictures a post shows, read from the document it was captured with.
 *
 * The collector stores each post as a Prolog term, base64 encoded. The
 * pictures are already in there; nothing has ever read them out.
 *
 * @phpstan-type Picture array{thumb: string, full: string, alt: string, kind: string, width?: int, height?: int}
 */
final class PicturesInDocument
{
    // A picture is written either as a pair, under a post's own images, or
    // as a term, under the preview of a link. Both forms appear in the
    // store, so both are read.
    private const SHOWN_AS_PAIR = '/string\("thumb"\)-string\("([^"]+)"\)/';
    private const SHOWN_AS_TERM = '/t\(thumb,"([^"]+)"/';
    private const FULL = '/string\("fullsize"\)-string\("([^"]+)"\)/';
    private const DESCRIBED = '/string\("alt"\)-string\(("([^"]*)"|\[\])\)/';
    private const SHAPED = '/string\("height"\)-number\((\d+)\),string\("width"\)-number\((\d+)\)/';

    /**
     * @return array<int, array<string, mixed>>
     */
    public function of(?string $document): array
    {
        if ($document === null || $document === '') {
            return [];
        }

        $read = base64_decode($document, true);

        if ($read === false) {
            return [];
        }

        $embed = $this->embedOf($read);

        if ($embed === null) {
            return [];
        }

        return $this->picturesOf($embed);
    }

    /**
     * The avatar and the banner of the outlet sit in the same document, so
     * only what the embed itself holds is a picture the post shows. The
     * term is walked to its matching close rather than to a marker: `,<,`
     * and `-` are the tree's own balance, and appear inside the embed as
     * often as after it.
     */
    private function embedOf(string $read): ?string
    {
        $at = strpos($read, 't(embed,');

        if ($at === false) {
            return null;
        }

        $depth = 0;
        $quoted = false;
        $length = strlen($read);

        for ($seen = $at; $seen < $length; $seen++) {
            $letter = $read[$seen];

            if ($quoted) {
                if ($letter === '\\') {
                    $seen++;

                    continue;
                }

                if ($letter === '"') {
                    $quoted = false;
                }

                continue;
            }

            if ($letter === '"') {
                $quoted = true;

                continue;
            }

            if ($letter === '(' || $letter === '[') {
                $depth++;

                continue;
            }

            if ($letter === ')' || $letter === ']') {
                $depth--;

                if ($depth === 0) {
                    return substr($read, $at, $seen - $at + 1);
                }
            }
        }

        return substr($read, $at);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function picturesOf(string $embed): array
    {
        if (preg_match(self::SHOWN_AS_PAIR, $embed, $shown) === 1) {
            $address = $shown[1];
        } elseif (preg_match(self::SHOWN_AS_TERM, $embed, $shown) === 1) {
            $address = $shown[1];
        } else {
            return [];
        }

        $alt = preg_match(self::DESCRIBED, $embed, $described) === 1 ? ($described[2] ?? '') : '';
        $linked = str_contains($embed, 't(external,');

        $picture = [
            'thumb' => $address,
            'full' => $linked || preg_match(self::FULL, $embed, $full) !== 1 ? $address : $full[1],
            'alt' => $alt,
            'kind' => $linked ? 'link' : 'picture',
        ];

        if (!$linked && preg_match(self::SHAPED, $embed, $shaped) === 1) {
            $picture['height'] = (int) $shaped[1];
            $picture['width'] = (int) $shaped[2];
        }

        return [$picture];
    }
}

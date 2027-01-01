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
    // A video and a gallery call it a thumbnail.
    private const SHOWN_AS_PAIR = '/string\("thumb(?:nail)?"\)-string\("([^"]+)"\)/';
    private const SHOWN_AS_TERM = '/t\(thumb(?:nail)?,"([^"]+)"/';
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
     * The author sits in the same document, with an avatar, a banner and the
     * preview of whatever they last broadcast, so only what the embed itself
     * holds is a picture the post shows. A post that quotes another keeps its
     * own pictures apart from the quoted one's, under `media`.
     */
    private function embedOf(string $read): ?string
    {
        $embed = $this->valueOf($read, 'embed');

        return $embed === null ? null : ($this->valueOf($embed, 'media') ?? $embed);
    }

    /**
     * What a tree holds under a key. A node is written
     * `t(Key, Value, Balance, Left, Right)`: the two last are other keys of
     * the same tree, never part of the value.
     */
    private function valueOf(string $tree, string $key): ?string
    {
        if (!str_starts_with($tree, 't(')) {
            return null;
        }

        $parts = $this->argumentsOf($tree);

        if ($parts[0] === $key) {
            return $parts[1] ?? null;
        }

        foreach (array_slice($parts, 3, 2) as $branch) {
            $value = $this->valueOf($branch, $key);

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return non-empty-list<string>
     */
    private function argumentsOf(string $node): array
    {
        $arguments = [];
        $start = 2;
        $depth = 0;
        $quote = null;
        $length = strlen($node);

        for ($seen = $start; $seen < $length; $seen++) {
            $letter = $node[$seen];

            if ($quote !== null) {
                if ($letter === '\\') {
                    $seen++;
                } elseif ($letter === $quote) {
                    $quote = null;
                }
            } elseif ($letter === '"' || $letter === "'") {
                $quote = $letter;
            } elseif ($letter === '(' || $letter === '[') {
                $depth++;
            } elseif (($letter === ')' || $letter === ']') && $depth > 0) {
                $depth--;
            } elseif ($letter === ')') {
                break;
            } elseif ($letter === ',' && $depth === 0) {
                $arguments[] = substr($node, $start, $seen - $start);
                $start = $seen + 1;
            }
        }

        $arguments[] = substr($node, $start, $seen - $start);

        return $arguments;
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
        $address = str_replace('%3A', ':', $address);

        $picture = [
            'thumb' => $address,
            'full' => $linked || preg_match(self::FULL, $embed, $full) !== 1 ? $address : $full[1],
            'alt' => $alt,
            'kind' => $linked ? 'link' : 'picture',
        ];

        return [$linked ? $picture : $picture + $this->shapeOf($embed)];
    }

    /**
     * @return array{height?: int, width?: int}
     */
    private function shapeOf(string $embed): array
    {
        if (preg_match(self::SHAPED, $embed, $shaped) === 1) {
            return ['height' => (int) $shaped[1], 'width' => (int) $shaped[2]];
        }

        $shape = $this->valueOf($embed, 'aspectRatio');

        if ($shape === null) {
            return [];
        }

        $height = (int) $this->valueOf($shape, 'height');
        $width = (int) $this->valueOf($shape, 'width');

        return $height > 0 && $width > 0 ? ['height' => $height, 'width' => $width] : [];
    }
}

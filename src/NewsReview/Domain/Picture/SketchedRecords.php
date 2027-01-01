<?php

declare(strict_types=1);

namespace App\NewsReview\Domain\Picture;

/** Puts beside each picture of a day's records the sketch held for it. */
final readonly class SketchedRecords
{
    public function __construct(private PictureSketches $sketches)
    {
    }

    /**
     * @template Key of array-key
     *
     * @param array<Key, array<string, mixed>> $records
     *
     * @return array<Key, array<string, mixed>>
     */
    public function of(array $records): array
    {
        $addresses = self::addressesIn($records);
        $codes = $addresses === [] ? [] : $this->sketches->of($addresses);

        if ($codes === []) {
            return $records;
        }

        foreach ($records as $at => $record) {
            foreach (self::picturesOf($record) as $place => $picture) {
                $code = $codes[$picture['thumb']] ?? null;

                if ($code !== null) {
                    $record['illustrations'][$place] = $picture + ['sketch' => $code];
                }
            }

            $records[$at] = $record;
        }

        return $records;
    }

    /**
     * @param array<array-key, array<string, mixed>> $records
     *
     * @return list<string>
     */
    public static function addressesIn(array $records): array
    {
        $addresses = [];

        foreach ($records as $record) {
            foreach (self::picturesOf($record) as $picture) {
                $addresses[$picture['thumb']] = true;
            }
        }

        return array_map(strval(...), array_keys($addresses));
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array<array-key, array{thumb: string, ...}>
     */
    private static function picturesOf(array $record): array
    {
        $pictures = $record['illustrations'] ?? null;

        return array_filter(
            is_array($pictures) ? $pictures : [],
            static fn(mixed $picture): bool => is_array($picture)
                && is_string($picture['thumb'] ?? null)
                && $picture['thumb'] !== '',
        );
    }
}

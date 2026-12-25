<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Snapshot;

/**
 * Bluesky lists whose members are ranked into a daily top 10.
 *
 * Clients name a list by its uid(). The case value names that list's snapshot
 * files, all in one directory: <date>.<list>.<ranking>.json, and is still
 * accepted as `?list=` for clients that have not moved. French media
 * first-sighting snapshots predate the other lists and rankings and keep
 * their <date>.json name.
 */
enum PublisherList: string
{
    case FrenchMedia = 'fr';
    case CoopMedias = 'coop-medias';
    // Members of either list, each post counted once.
    case FrenchAndCoopMedias = 'fr-coop-medias';
    case UsMedia = 'us';

    /**
     * This list's identifier on the wire: opaque, and stable across any change
     * of label, membership or underlying Bluesky list.
     */
    public function uid(): string
    {
        return match ($this) {
            self::FrenchMedia => 'dbde0e4b-0635-44a6-a7ed-9968b32beb42',
            self::CoopMedias => 'fa641b2b-b947-44af-9c81-cc6048fcd841',
            self::FrenchAndCoopMedias => '143e7a63-8872-4c0d-8482-bdd1f6c60d45',
            self::UsMedia => 'd755564c-d900-4ae7-b497-12382df396d1',
        };
    }

    public static function tryFromUid(string $uid): ?self
    {
        foreach (self::cases() as $list) {
            if ($list->uid() === $uid) {
                return $list;
            }
        }

        return null;
    }

    public static function fromQuery(mixed $value): self
    {
        if ($value === null || $value === '') {
            return self::FrenchMedia;
        }

        if (!is_string($value)) {
            throw new UnknownPublisherList('(non-string)');
        }

        return self::tryFromUid($value)
            ?? self::tryFrom($value)
            ?? throw new UnknownPublisherList($value);
    }

    public function snapshotFileName(string $date, Ranking $ranking = Ranking::FirstSighting): string
    {
        if ($this === self::FrenchMedia && $ranking === Ranking::FirstSighting) {
            return $date . '.json';
        }

        return $date . '.' . $this->value . '.' . $ranking->value . '.json';
    }
}

<?php
declare(strict_types=1);

namespace App\Studio\Domain;

interface Posts
{
    /** @return list<OwnPost> what an account wrote between two moments, newest first */
    public function by(string $did, \DateTimeImmutable $from, \DateTimeImmutable $to): array;

    /**
     * @param list<string> $uris
     * @return array<string, OwnPost> keyed by address; a post that is gone is absent
     */
    public function named(array $uris): array;
}

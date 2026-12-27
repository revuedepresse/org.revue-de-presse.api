<?php
declare(strict_types=1);

namespace App\Newsletter\Domain\Service;

use App\Newsletter\Domain\ValueObject\Edition;

/**
 * The editions this installation sends and takes sign-ups for.
 *
 * An edition is built and merged before it is published, exactly as the site
 * does it: until its flag is set, the API behaves as though the edition did
 * not exist — no letter is sent for it, and the form refuses it rather than
 * confirming a subscription nobody can read yet.
 *
 * The flag names the US edition because that is the one being introduced; the
 * French editions are published and have no flag to wait for.
 */
final class PublishedEditions
{
    public function __construct(private readonly bool $usEditionEnabled) {}

    /** @return list<Edition> */
    public function all(): array
    {
        return array_values(array_filter(Edition::cases(), $this->isPublished(...)));
    }

    public function isPublished(Edition $edition): bool
    {
        return $edition !== Edition::UsMedia || $this->usEditionEnabled;
    }

    /**
     * Those of them that are published, in the order asked for.
     *
     * @param list<Edition> $editions
     * @return list<Edition>
     */
    public function only(array $editions): array
    {
        return array_values(array_filter($editions, $this->isPublished(...)));
    }
}

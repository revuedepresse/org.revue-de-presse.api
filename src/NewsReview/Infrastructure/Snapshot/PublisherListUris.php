<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Snapshot;

use App\NewsReview\Domain\Snapshot\PublisherList;

/**
 * The Bluesky lists each publisher list ranks, as configured for this
 * deployment. Keys are the values clients pass as `?list=`.
 */
final class PublisherListUris
{
    /** @param array<string, list<string>> $urisByList */
    public function __construct(private readonly array $urisByList)
    {
    }

    /** @return non-empty-list<string> at:// list URIs */
    public function of(PublisherList $list): array
    {
        $uris = array_values($this->urisByList[$list->value] ?? []);

        if ($uris === []) {
            throw new \LogicException(
                sprintf('No Bluesky list is configured for publisher list "%s".', $list->value)
            );
        }

        return $uris;
    }
}

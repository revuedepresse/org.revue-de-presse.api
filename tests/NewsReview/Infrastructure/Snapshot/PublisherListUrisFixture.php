<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Snapshot;

use App\NewsReview\Infrastructure\Snapshot\PublisherListUris;

/**
 * The list map this deployment configures, for tests that seed the same URIs.
 */
final class PublisherListUrisFixture
{
    public const FR = 'at://did:plc:hsvsr3edhbdymtjrg5cifbce/app.bsky.graph.list/3lbcwg7qq3z2h';
    public const COOP = 'at://did:plc:hsvsr3edhbdymtjrg5cifbce/app.bsky.graph.list/3mymhj5akx32w';
    public const US = 'at://did:plc:hsvsr3edhbdymtjrg5cifbce/app.bsky.graph.list/3n5itg2z2kk2b';

    public static function create(): PublisherListUris
    {
        return new PublisherListUris([
            'fr'             => [self::FR],
            'coop-medias'    => [self::COOP],
            'fr-coop-medias' => [self::FR, self::COOP],
            'us'             => [self::US],
        ]);
    }
}

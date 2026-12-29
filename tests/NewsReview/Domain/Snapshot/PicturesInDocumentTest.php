<?php

declare(strict_types=1);

namespace App\Tests\NewsReview\Domain\Snapshot;

use App\NewsReview\Domain\Snapshot\PicturesInDocument;
use PHPUnit\Framework\TestCase;

final class PicturesInDocumentTest extends TestCase
{
    private const OWN_PICTURE = 't(embed,t(images,[pairs(['
        . 'string("thumb")-string("https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:a/one"),'
        . 'string("fullsize")-string("https://cdn.bsky.app/img/feed_fullsize/plain/did:plc:a/one"),'
        . 'string("alt")-string("une photo"),'
        . 'string("aspectRatio")-pairs([string("height")-number(666),string("width")-number(1000)])'
        . '])],<,t(\'$type\',"app.bsky.embed.images#view",-,t,t';

    public function test_a_post_carrying_its_own_picture_states_both_sizes_and_its_shape(): void
    {
        $seen = (new PicturesInDocument())->of(base64_encode(self::OWN_PICTURE));

        self::assertCount(1, $seen);
        self::assertSame('https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:a/one', $seen[0]['thumb']);
        self::assertSame('https://cdn.bsky.app/img/feed_fullsize/plain/did:plc:a/one', $seen[0]['full']);
        self::assertSame('une photo', $seen[0]['alt']);
        self::assertSame(1000, $seen[0]['width']);
        self::assertSame(666, $seen[0]['height']);
    }

    public function test_the_outlet_s_own_avatar_and_banner_are_not_the_post_s_pictures(): void
    {
        $document = self::OWN_PICTURE
            . ',string("avatar")-string("https://cdn.bsky.app/img/avatar/plain/did:plc:a/face")'
            . ',string("banner")-string("https://cdn.bsky.app/img/banner/plain/did:plc:a/wide")';

        $seen = (new PicturesInDocument())->of(base64_encode($document));

        self::assertCount(1, $seen);
        self::assertStringNotContainsString('avatar', $seen[0]['thumb']);
        self::assertStringNotContainsString('banner', $seen[0]['thumb']);
    }

    public function test_a_post_whose_link_shows_a_picture_states_the_one_size_it_has(): void
    {
        $document = 't(embed,t(external,pairs(['
            . 'string("uri")-string("https://example.test/article"),'
            . 'string("title")-string("Un titre"),'
            . 'string("thumb")-string("https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:b/link")'
            . ']),<,t(\'$type\',"app.bsky.embed.external#view",-,t,t';

        $seen = (new PicturesInDocument())->of(base64_encode($document));

        self::assertCount(1, $seen);
        self::assertSame('link', $seen[0]['kind']);
        self::assertSame($seen[0]['thumb'], $seen[0]['full']);
        self::assertArrayNotHasKey('width', $seen[0]);
    }

    /**
     * The collector writes a link's preview as terms rather than as pairs,
     * and `,<,` is the tree's own balance marker rather than the end of
     * anything, so it appears inside the embed as well as after it.
     */
    public function test_a_link_preview_is_read_from_the_terms_the_collector_writes(): void
    {
        $document = 't(embed,t(external,t(title,"Un titre",<,'
            . 't(thumb,"https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:b/link",<,'
            . 't(description,"Un resume",-,t,t),t),'
            . 't(uri,"https://example.test/article",-,t,t)),-,t,t)';

        $seen = (new PicturesInDocument())->of(base64_encode($document));

        self::assertCount(1, $seen);
        self::assertSame('https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:b/link', $seen[0]['thumb']);
        self::assertSame('link', $seen[0]['kind']);
    }

    /**
     * The outlet's own avatar sits outside the embed in the same document;
     * reading to the end of the document would take it for the post's own.
     */
    public function test_a_picture_outside_the_embed_is_not_the_post_s(): void
    {
        $document = 't(embed,t(external,t(uri,"https://example.test/a",-,t,t)),<,'
            . 't(author,t(avatar,"https://cdn.bsky.app/img/avatar/plain/did:plc:c/face",-,t,t),-,t,t)';

        self::assertSame([], (new PicturesInDocument())->of(base64_encode($document)));
    }

    public function test_a_post_with_nothing_to_show_states_no_picture(): void
    {
        self::assertSame([], (new PicturesInDocument())->of(base64_encode('t(text,"rien",-,t,t')));
    }

    public function test_a_document_that_is_not_readable_costs_the_post_its_pictures_only(): void
    {
        self::assertSame([], (new PicturesInDocument())->of('not base64 at all !!'));
        self::assertSame([], (new PicturesInDocument())->of(null));
    }
}

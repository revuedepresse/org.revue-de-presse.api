<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Domain\Publication;

use App\NewsReview\Domain\Publication\LinkCard;
use PHPUnit\Framework\TestCase;

final class LinkCardTest extends TestCase
{
    /**
     * Shortened from the record stored for
     * at://did:plc:baubqpcuoesmvjiimxlers3v/app.bsky.feed.post/3n5pq3ky5aw2s,
     * whose text names no address at all: the article is reachable only
     * through the card.
     */
    private const WITH_CARD = <<<'TERM'
        t(likeCount,3,-,t(embed,t(external,t(title,"Magasins Grand Frais\xa0\: les coûts cachés de la perfection en rayon",<,t(thumb,"https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:baubqpcuoesmvjiimxlers3v/bafkreib5wg63sbcuqzcjlfz2yitvihlnwfp4r3mgoif2rrh7q5s7osgf3e",<,t(description,[],-,t,t),t),t(uri,"https://www.altereco.media/izo",-,t,t)),<,t('$type',"app.bsky.embed.external#view",-,t,t),t),-,t(uri,"at://did:plc:baubqpcuoesmvjiimxlers3v/app.bsky.feed.post/3n5pq3ky5aw2s",<,t(repostCount,3,-,t,t),t)))
        TERM;

    public function test_it_reads_the_address_a_card_carries(): void
    {
        $card = LinkCard::fromStoredRecord(self::WITH_CARD);

        self::assertNotNull($card);
        self::assertSame('https://www.altereco.media/izo', $card->url);
    }

    public function test_it_keeps_the_card_title_as_stored_for_the_caller_to_clean(): void
    {
        $card = LinkCard::fromStoredRecord(self::WITH_CARD);

        self::assertNotNull($card);
        self::assertSame(
            'Magasins Grand Frais\xa0\: les coûts cachés de la perfection en rayon',
            $card->title,
        );
    }

    public function test_a_post_with_no_card_has_none(): void
    {
        $images = 't(likeCount,9,-,t(embed,t(images,[pairs([string("thumb")-string("https://cdn.bsky.app/img/x")])],<,t(\'$type\',"app.bsky.embed.images#view",-,t,t),t),-,t,t))';

        self::assertNull(LinkCard::fromStoredRecord($images));
    }

    /**
     * Records collected for the US list spell out the keys a post does not
     * use. `external` is present and null there, and the address that
     * follows it in the term belongs to the post, not to a card.
     */
    public function test_an_explicitly_empty_card_is_no_card(): void
    {
        $empty = 't(external,null,-,t,t)),t(video,null,<,t(record,null,-,t,t)),t(uri,"at://did:plc:dzezcmpb3fhcpns4n4xm4ur5/app.bsky.feed.post/3n53aip6ev522",-,t,t)';

        self::assertNull(LinkCard::fromStoredRecord($empty));
    }

    public function test_a_card_with_no_title_still_gives_its_address(): void
    {
        $untitled = 't(embed,t(external,t(description,[],-,t,t(uri,"https://example.org/article",-,t,t)),<,t(\'$type\',"app.bsky.embed.external#view",-,t,t),t),-,t,t)';

        $card = LinkCard::fromStoredRecord($untitled);

        self::assertNotNull($card);
        self::assertSame('https://example.org/article', $card->url);
        self::assertNull($card->title);
    }

    public function test_it_reads_nothing_from_an_empty_record(): void
    {
        self::assertNull(LinkCard::fromStoredRecord(''));
    }

    public function test_it_names_the_site_the_card_points_at(): void
    {
        self::assertSame('altereco.media', (new LinkCard('https://www.altereco.media/izo', null))->host());
        self::assertSame('lemonde.fr', (new LinkCard('https://lemonde.fr/a/b?c=d', null))->host());
    }

    public function test_an_address_with_no_host_names_nothing(): void
    {
        self::assertNull((new LinkCard('https://', null))->host());
    }
}

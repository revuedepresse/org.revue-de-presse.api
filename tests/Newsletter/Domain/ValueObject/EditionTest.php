<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Domain\ValueObject;

use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Domain\ValueObject\InvalidEdition;
use App\NewsReview\Domain\Snapshot\PublisherList;
use PHPUnit\Framework\TestCase;

final class EditionTest extends TestCase
{
    public function test_a_form_asks_for_one_edition_or_both(): void
    {
        self::assertSame([Edition::FrenchMedia], Edition::listFromForm(null));
        self::assertSame([Edition::CoopMedias], Edition::listFromForm('coop-medias'));
        // "both" is two letters, one per list; the combined letter is asked for by name.
        self::assertSame([Edition::FrenchMedia, Edition::CoopMedias], Edition::listFromForm('both'));
        self::assertSame([Edition::FrenchAndCoopMedias], Edition::listFromForm('fr-coop-medias'));
        self::assertSame([Edition::FrenchMedia, Edition::CoopMedias], Edition::listFromForm(['coop-medias', 'fr', 'fr']));
    }

    public function test_the_us_edition_is_asked_for_by_name(): void
    {
        self::assertSame([Edition::UsMedia], Edition::listFromForm('us'));
        // "both" names the two French letters, and says nothing about this one.
        self::assertNotContains(Edition::UsMedia, Edition::listFromForm('both'));
    }

    public function test_each_edition_speaks_the_language_of_its_readers(): void
    {
        self::assertSame('fr', Edition::FrenchMedia->language());
        self::assertSame('fr', Edition::CoopMedias->language());
        self::assertSame('fr', Edition::FrenchAndCoopMedias->language());
        self::assertSame('en', Edition::UsMedia->language());

        self::assertSame('fr_FR', Edition::FrenchMedia->locale());
        self::assertSame('en_US', Edition::UsMedia->locale());
    }

    public function test_the_us_edition_words_its_letter_in_english(): void
    {
        $edition = Edition::UsMedia;

        self::assertSame('Revue de presse — December 26, 2026', $edition->subject('December 26, 2026'));
        self::assertStringContainsString('US', $edition->newsletterName());
        self::assertStringContainsString('Top 10 posts', $edition->headline('December 26, 2026'));
        self::assertSame('Unsubscribe', $edition->unsubscribeLabel());
        self::assertStringContainsString('you subscribed', $edition->subscriptionNotice());
    }

    public function test_a_french_edition_keeps_its_own_words(): void
    {
        $edition = Edition::FrenchMedia;

        self::assertSame('Revue de presse — 26 décembre 2026', $edition->subject('26 décembre 2026'));
        self::assertStringContainsString('médias français', $edition->headline('26 décembre 2026'));
        self::assertSame('Se désabonner', $edition->unsubscribeLabel());
        self::assertStringContainsString('abonné', $edition->subscriptionNotice());
    }

    // Each edition reads its own list, and the newsletter names a list by the
    // same value the snapshots do.
    public function test_every_edition_names_a_publisher_list(): void
    {
        $lists = array_map(
            static fn (PublisherList $list): string => $list->value,
            PublisherList::cases(),
        );

        foreach (Edition::cases() as $edition) {
            self::assertContains(
                $edition->value,
                $lists,
                sprintf('%s names no publisher list', $edition->value),
            );
        }
    }

    /**
     * The site serves no /fr-FR address until its edition-prefix work
     * deploys, and these variables are set nowhere, so a default naming one
     * is a live 404 in a letter already sent. This fails the moment any
     * French address the API emits is moved forward again.
     */
    public function test_no_french_address_claims_the_prefix_before_the_site_serves_it(): void
    {
        foreach (Edition::cases() as $edition) {
            if ($edition->language() === 'en') {
                continue;
            }

            self::assertStringNotContainsString(
                '/fr-FR',
                $edition->siteUrl(),
                sprintf('%s links readers at an address the site does not serve yet', $edition->value),
            );
        }
    }

    public function test_an_unknown_edition_is_refused(): void
    {
        $this->expectException(InvalidEdition::class);

        Edition::listFromForm(['fr', 'all']);
    }
}

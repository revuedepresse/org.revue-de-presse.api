<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Domain\Service;

use App\Newsletter\Domain\Service\PublishedEditions;
use App\Newsletter\Domain\ValueObject\Edition;
use PHPUnit\Framework\TestCase;

final class PublishedEditionsTest extends TestCase
{
    public function test_the_us_edition_waits_for_its_flag(): void
    {
        $unpublished = new PublishedEditions(false);

        self::assertFalse($unpublished->isPublished(Edition::UsMedia));
        self::assertNotContains(Edition::UsMedia, $unpublished->all());
        self::assertSame([], $unpublished->only([Edition::UsMedia]));
    }

    public function test_setting_the_flag_publishes_it(): void
    {
        $published = new PublishedEditions(true);

        self::assertTrue($published->isPublished(Edition::UsMedia));
        self::assertContains(Edition::UsMedia, $published->all());
        self::assertSame([Edition::UsMedia], $published->only([Edition::UsMedia]));
    }

    /**
     * Backward compatibility, stated as a test: a deploy carrying the US
     * edition must leave the French letters exactly as they were, whichever
     * way the flag is set.
     */
    public function test_the_french_editions_are_published_either_way(): void
    {
        $french = array_filter(
            Edition::cases(),
            static fn (Edition $edition): bool => $edition !== Edition::UsMedia,
        );

        foreach ([false, true] as $flag) {
            $editions = new PublishedEditions($flag);

            self::assertSame(
                $french,
                $editions->only($french),
                sprintf('the French letters must survive the flag being %s', $flag ? 'set' : 'unset'),
            );
        }
    }

    public function test_it_keeps_the_order_it_was_asked_in(): void
    {
        $editions = new PublishedEditions(true);
        $asked = [Edition::CoopMedias, Edition::UsMedia, Edition::FrenchMedia];

        self::assertSame($asked, $editions->only($asked));
    }
}

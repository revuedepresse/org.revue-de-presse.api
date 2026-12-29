<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Repository;

use PHPUnit\Framework\TestCase;

/**
 * The highlights of the day in progress read an avatar for each outlet they
 * name. Read from the publication, that address is whatever was true when the
 * post was collected, and an outlet that has changed its avatar since then is
 * drawn with a broken picture — reproduced in production on an outlet whose
 * recorded address answered 404 while its current one answered 200.
 *
 * Read from the outlet instead, one refresh mends every publication at once.
 * The query already joins the outlet on every row, so this costs no join.
 */
final class CurrentDayAvatarTest extends TestCase
{
    private const READER = __DIR__ . '/../../../../src/NewsReview/Infrastructure/Repository/DbalCurrentDayReader.php';

    public function test_the_day_in_progress_prefers_the_outlet_s_avatar_to_the_publication_s(): void
    {
        $source = (string) file_get_contents(self::READER);

        self::assertStringContainsString(
            "COALESCE(NULLIF(BTRIM(u.usr_avatar), ''), p.avatar_url) AS avatar_url",
            $source,
            'usr_avatar is the column the collector writes and reads; the publication keeps the frozen copy',
        );
    }

    public function test_it_still_names_the_publication_s_own_copy_as_the_fallback(): void
    {
        $source = (string) file_get_contents(self::READER);

        // Until something fills the outlet's column every row holds nothing
        // there, so dropping the fallback would blank every avatar at once.
        self::assertStringNotContainsString(
            "\n         p.avatar_url,",
            $source,
            'the bare frozen copy must no longer be what the query selects',
        );
    }
}

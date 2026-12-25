<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Domain\Snapshot;

use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\UnknownPublisherList;
use PHPUnit\Framework\TestCase;

final class PublisherListTest extends TestCase
{
    public function test_every_list_has_a_uid_of_its_own(): void
    {
        $uids = array_map(static fn(PublisherList $l): string => $l->uid(), PublisherList::cases());

        self::assertCount(count(PublisherList::cases()), array_unique($uids));

        foreach ($uids as $uid) {
            self::assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
                $uid,
            );
        }
    }

    public function test_a_uid_names_the_list_it_was_minted_for(): void
    {
        foreach (PublisherList::cases() as $list) {
            self::assertSame($list, PublisherList::fromQuery($list->uid()));
        }
    }

    public function test_the_names_clients_already_send_keep_working(): void
    {
        self::assertSame(PublisherList::FrenchMedia, PublisherList::fromQuery('fr'));
        self::assertSame(PublisherList::CoopMedias, PublisherList::fromQuery('coop-medias'));
        self::assertSame(PublisherList::FrenchAndCoopMedias, PublisherList::fromQuery('fr-coop-medias'));
    }

    public function test_a_missing_value_is_still_the_french_media(): void
    {
        self::assertSame(PublisherList::FrenchMedia, PublisherList::fromQuery(null));
        self::assertSame(PublisherList::FrenchMedia, PublisherList::fromQuery(''));
    }

    public function test_an_unknown_value_is_rejected(): void
    {
        $this->expectException(UnknownPublisherList::class);

        PublisherList::fromQuery('00000000-0000-4000-8000-000000000000');
    }

    public function test_a_uid_does_not_change_which_snapshot_file_is_read(): void
    {
        self::assertSame(
            '2026-12-24.coop-medias.end-of-day.json',
            PublisherList::fromQuery(PublisherList::CoopMedias->uid())
                ->snapshotFileName('2026-12-24', \App\NewsReview\Domain\Snapshot\Ranking::EndOfDay),
        );
    }
}

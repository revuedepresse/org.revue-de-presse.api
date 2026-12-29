<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Domain\Model;

use App\NewsReview\Domain\Model\HighlightDtoHydrator;
use PHPUnit\Framework\TestCase;

final class HighlightDtoHydratorTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function row(array $over = []): array
    {
        return $over + [
            'publicationId' => 'at://did:plc:anyone/app.bsky.feed.post/anything',
            'screenName'    => 'a.publisher',
            'avatarUrl'     => 'https://example.test/face.jpg',
            'text'          => 'what the post said',
            'reposts'       => 3,
            'likes'         => 4,
            'replies'       => 5,
            'date'          => '2026-12-28 12:29:00',
            'url'           => 'https://example.test/post',
        ];
    }

    public function test_a_row_read_back_keeps_the_pictures_it_was_stored_with(): void
    {
        $shown = [[
            'thumb'  => 'https://example.test/thumb.jpeg',
            'full'   => 'https://example.test/full.jpeg',
            'alt'    => 'what it showed',
            'kind'   => 'picture',
            'width'  => 1000,
            'height' => 666,
        ]];

        $dtos = HighlightDtoHydrator::fromRows([$this->row(['illustrations' => $shown])]);

        self::assertSame($shown, $dtos[0]->illustrations);
    }

    public function test_a_row_stored_without_pictures_reads_back_with_none(): void
    {
        $dtos = HighlightDtoHydrator::fromRows([$this->row()]);

        self::assertSame([], $dtos[0]->illustrations);
    }

    public function test_a_row_whose_pictures_are_not_a_list_reads_back_with_none(): void
    {
        $dtos = HighlightDtoHydrator::fromRows([$this->row(['illustrations' => 'not a list'])]);

        self::assertSame([], $dtos[0]->illustrations);
    }
}

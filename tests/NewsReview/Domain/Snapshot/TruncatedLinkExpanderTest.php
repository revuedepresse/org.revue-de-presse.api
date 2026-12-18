<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Domain\Snapshot;

use App\NewsReview\Domain\Snapshot\TruncatedLinkExpander;
use PHPUnit\Framework\TestCase;

final class TruncatedLinkExpanderTest extends TestCase
{
    private TruncatedLinkExpander $expander;

    protected function setUp(): void
    {
        $this->expander = new TruncatedLinkExpander();
    }

    public function test_it_puts_the_whole_address_back(): void
    {
        $text = "on revient sur dix ans de répression\n\nwww.youtube.com/watch?v=X0HY...";
        $links = ['https://www.youtube.com/watch?v=X0HYRAfeD6o&t=1234s'];

        self::assertSame(
            "on revient sur dix ans de répression\n\nhttps://www.youtube.com/watch?v=X0HYRAfeD6o&t=1234s",
            $this->expander->expand($text, $links),
        );
    }

    public function test_it_reads_the_single_character_ellipsis_too(): void
    {
        $text = 'notre enquête : disclose.ngo/fr/article/d…';
        $links = ['https://disclose.ngo/fr/article/des-mercenaires-francais'];

        self::assertSame(
            'notre enquête : https://disclose.ngo/fr/article/des-mercenaires-francais',
            $this->expander->expand($text, $links),
        );
    }

    public function test_it_takes_the_link_the_cut_address_begins(): void
    {
        $text = 'deux liens : bonpote.com/le-climat-n...';
        $links = [
            'https://www.politis.fr/boutique/magazines-unite/',
            'https://bonpote.com/le-climat-nest-pas-une-opinion/',
        ];

        self::assertSame(
            'deux liens : https://bonpote.com/le-climat-nest-pas-une-opinion/',
            $this->expander->expand($text, $links),
        );
    }

    public function test_it_leaves_whole_addresses_as_their_author_wrote_them(): void
    {
        $text = 'lire sur reporterre.net/Le-glyphosate';

        self::assertSame($text, $this->expander->expand($text, ['https://reporterre.net/Le-glyphosate']));
    }

    public function test_it_leaves_a_cut_address_alone_when_no_link_matches(): void
    {
        $text = 'source : lemonde.fr/article/xyz...';

        self::assertSame($text, $this->expander->expand($text, ['https://liberation.fr/autre']));
    }

    public function test_it_does_not_mistake_a_sentence_ending_for_a_cut_address(): void
    {
        $text = 'tout est dit dans reporterre.net/Le-glyphosate.';

        self::assertSame($text, $this->expander->expand($text, ['https://reporterre.net/Le-glyphosate']));
    }
}

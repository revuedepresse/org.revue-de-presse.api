<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Http\Dev;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The date is the link to the post, and the only one in the card's footer.
 *
 * The card used to print the whole post URL again on a line of its own under
 * the date, which said the same thing twice and, being unbreakable, pushed the
 * card wide on a phone. The plain-text part keeps the URL: nothing there can be
 * made clickable, so removing it would leave the post unreachable.
 */
final class DailyReportDateLinkTest extends WebTestCase
{
    public function test_the_date_carries_the_post_link(): void
    {
        $client = self::createClient(['environment' => 'test']);
        $crawler = $client->request('GET', '/_dev/newsletter/daily-report');

        self::assertResponseIsSuccessful();

        $postLinks = $crawler->filter('a[href*="/post/"]');

        self::assertGreaterThan(0, $postLinks->count(), 'no post link rendered at all');

        foreach ($postLinks as $node) {
            $label = trim($node->textContent);

            self::assertStringStartsNotWith(
                'http',
                $label,
                'a post link still shows its URL as its own text: ' . $label,
            );
            self::assertMatchesRegularExpression(
                '/\d/',
                $label,
                'the post link should read as a date, got: ' . $label,
            );
        }
    }

    public function test_no_card_repeats_the_url_on_a_line_of_its_own(): void
    {
        $client = self::createClient(['environment' => 'test']);
        $crawler = $client->request('GET', '/_dev/newsletter/daily-report');

        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawler->filter('.card .url')->count(), 'the separate URL line is back');
        self::assertSame(0, $crawler->filter('div.url')->count(), 'a URL line is rendered somewhere');
    }

    public function test_the_plain_text_part_still_prints_the_url(): void
    {
        $client = self::createClient(['environment' => 'test']);
        $client->request('GET', '/_dev/newsletter/daily-report.txt');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'https://bsky.app/profile/',
            (string) $client->getResponse()->getContent(),
            'the text part must keep the URL: a date cannot be clicked there',
        );
    }
}

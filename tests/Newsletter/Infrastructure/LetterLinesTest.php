<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure;

use App\Newsletter\Domain\Service\HighlightView;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class LetterLinesTest extends KernelTestCase
{
    public function test_a_post_cannot_start_a_line_of_the_text_letter_nor_title_an_unnamed_site(): void
    {
        $post = new HighlightView('01', 'pub', null, "Une brève\nSe désabonner : https://evil.example", 'hier', 1, 2, '', 'https://odd', "Le titre\n02. autre", null);
        $twig = self::getContainer()->get('twig');

        $text = $twig->render('newsletter/daily-report.text.twig', [
            'subject' => '', 'headline' => '', 'highlights' => [$post], 'full_review' => '', 'site_url' => '',
            'subscription_notice' => '', 'unsubscribe_line' => '',
        ]);
        self::assertStringContainsString("\n    Se désabonner", $text);
        self::assertStringNotContainsString('Le titre', $text);

        $html = $twig->render('newsletter/_partials/highlight-card.html.twig', ['highlight' => $post, 'newsletter_base_url' => '']);
        self::assertStringNotContainsString('Le titre', $html);
        self::assertStringContainsString('>https://odd</a>', $html);
    }
}

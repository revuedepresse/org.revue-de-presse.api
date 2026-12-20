<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Mailer;

use App\Newsletter\Domain\Service\DailyReportRenderer;
use App\Newsletter\Infrastructure\Config\NewsletterConfig;
use App\Newsletter\Infrastructure\Http\Dev\PreviewFixtures;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Mime\Email;

/**
 * Every image a letter shows is linked off the configured base. Neither a
 * `data:` URI nor a `cid:` part reaches a subscriber: the first is refused by
 * Gmail and Outlook, the second is gated behind "load embedded images".
 */
final class EmailImagesTest extends KernelTestCase
{
    private function assetUrl(string $file): string
    {
        self::bootKernel();
        $base = self::getContainer()->get(NewsletterConfig::class)->baseUrl;

        return rtrim($base, '/') . '/' . $file;
    }

    public function test_confirmation_email_links_its_logo(): void
    {
        $email = (new TemplatedEmail())
            ->from(new Address('letters@revue-de-presse.org', 'Revue de presse'))
            ->to(new Address('reader@example.org'))
            ->subject('Confirmez votre abonnement à la Revue de presse')
            ->htmlTemplate('newsletter/confirm-email.html.twig')
            ->textTemplate('newsletter/confirm-email.text.twig')
            ->context([
                'confirm_url' => 'https://api.revue-de-presse.org/newsletter/confirm/token',
                'confirm_ttl_days' => 7,
                'newsletter_name' => 'la lettre des médias français',
            ]);

        $html = $this->renderHtml($email);

        self::assertStringContainsString(
            sprintf('<img src="%s"', $this->assetUrl('brand-logo.png')),
            $html,
        );
        self::assertNoImageTravelsWithTheMessage($email, $html);
    }

    public function test_daily_letter_links_its_logo_and_metric_icons(): void
    {
        self::bootKernel();
        $renderer = self::getContainer()->get(DailyReportRenderer::class);
        $date = new \DateTimeImmutable('2026-11-14');

        $email = $renderer->render(
            PreviewFixtures::sampleSubscriber(),
            PreviewFixtures::highlights(3, $date),
            $date,
        );

        $html = $this->renderHtml($email);

        foreach (['brand-logo.png', 'metric-reposts.png', 'metric-likes.png'] as $file) {
            self::assertStringContainsString(
                sprintf('<img src="%s"', $this->assetUrl($file)),
                $html,
            );
        }
        self::assertNoImageTravelsWithTheMessage($email, $html);
    }

    public function test_daily_letter_leaves_no_image_source_empty(): void
    {
        self::bootKernel();
        $renderer = self::getContainer()->get(DailyReportRenderer::class);
        $date = new \DateTimeImmutable('2026-11-14');

        $html = $this->renderHtml($renderer->render(
            PreviewFixtures::sampleSubscriber(),
            PreviewFixtures::highlights(3, $date),
            $date,
        ));

        self::assertStringNotContainsString('<img src=""', $html);
    }

    public function test_confirmation_page_links_the_same_logo(): void
    {
        self::bootKernel();
        $html = self::getContainer()->get('twig')->render('newsletter/confirmed.html.twig');

        self::assertStringNotContainsString('data:image', $html);
        self::assertStringContainsString(
            sprintf('<img src="%s"', $this->assetUrl('brand-logo.png')),
            $html,
        );
    }

    private static function assertNoImageTravelsWithTheMessage(Email $email, string $html): void
    {
        self::assertStringNotContainsString('data:image', $html);
        self::assertStringNotContainsString('cid:', $html);

        $inline = [];
        foreach ($email->getAttachments() as $attachment) {
            if ($attachment->getDisposition() === 'inline') {
                $inline[] = $attachment->getFilename();
            }
        }
        self::assertSame([], $inline);
    }

    private function renderHtml(Email $email): string
    {
        self::bootKernel();
        self::getContainer()->get(BodyRendererInterface::class)->render($email);

        return (string) $email->getHtmlBody();
    }
}

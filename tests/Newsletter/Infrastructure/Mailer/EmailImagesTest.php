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
 * Gmail and Outlook refuse a `data:` URI in an image, so no image a letter
 * carries may be inlined that way.
 *
 * The brand logo is linked over https, the way the publisher avatars already
 * are. A cid: part is gated behind "load embedded images" in clients that
 * still fetch remote ones, which left the header logo blocked while the
 * avatars beside it rendered.
 *
 * It is linked off the newsletter's own base URL rather than off the site:
 * the site serves its images with `Cross-Origin-Resource-Policy: same-site`,
 * which a client rendering the letter in a web view refuses to embed.
 */
final class EmailImagesTest extends KernelTestCase
{
    /**
     * Built from configuration, not pinned to a host: what the test holds the
     * templates to is that they name the configured base, so a letter and a
     * served page cannot end up pointing at different files.
     */
    private function logoUrl(): string
    {
        self::bootKernel();
        $base = self::getContainer()->get(NewsletterConfig::class)->baseUrl;

        return rtrim($base, '/') . '/brand-logo.png';
    }

    public function test_confirmation_email_links_its_logo_over_https(): void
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

        self::assertStringNotContainsString('data:image', $html);
        self::assertStringContainsString(sprintf('<img src="%s"', $this->logoUrl()), $html);
        self::assertSame([], $this->inlineImageNames($email));
    }

    public function test_daily_letter_links_its_logo_and_attaches_its_metric_icons(): void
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

        self::assertStringNotContainsString('data:image', $html);
        self::assertStringContainsString(sprintf('<img src="%s"', $this->logoUrl()), $html);

        // The logo no longer travels with the message. Three cards, and still
        // one part per icon: attaching inside the card would put a copy of
        // each icon in the message for every highlight.
        $attached = $this->inlineImageNames($email);
        sort($attached);
        self::assertSame(['metric-likes.png', 'metric-reposts.png'], $attached);

        // Each attached part is pointed at from the body, so none travels for
        // nothing. The cid is generated, not the file name, so the parts
        // themselves say what to look for.
        foreach ($email->getAttachments() as $attachment) {
            if ($attachment->getDisposition() !== 'inline') {
                continue;
            }
            self::assertStringContainsString(
                sprintf('cid:%s', $attachment->getContentId()),
                $html,
            );
        }
    }

    /**
     * The same partial heads the pages, which are served rather than sent.
     * They now point at the same URL as the letters, so one file being moved
     * or renamed cannot leave the two disagreeing.
     */
    public function test_confirmation_page_uses_the_same_logo_url(): void
    {
        self::bootKernel();
        $html = self::getContainer()->get('twig')->render('newsletter/confirmed.html.twig');

        self::assertStringNotContainsString('data:image', $html);
        self::assertStringContainsString(sprintf('<img src="%s"', $this->logoUrl()), $html);
    }

    private function renderHtml(Email $email): string
    {
        self::bootKernel();
        self::getContainer()->get(BodyRendererInterface::class)->render($email);

        return (string) $email->getHtmlBody();
    }

    /** @return string[] */
    private function inlineImageNames(Email $email): array
    {
        $names = [];
        foreach ($email->getAttachments() as $attachment) {
            if ($attachment->getDisposition() === 'inline') {
                $names[] = $attachment->getFilename();
            }
        }

        return $names;
    }
}

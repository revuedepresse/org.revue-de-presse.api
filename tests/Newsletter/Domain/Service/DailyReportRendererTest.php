<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Domain\Service;

use App\Newsletter\Domain\Entity\Subscriber;
use App\Newsletter\Domain\Service\DailyReportRenderer;
use App\Newsletter\Infrastructure\Config\NewsletterConfig;
use App\Newsletter\Domain\Service\HighlightView;
use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Domain\ValueObject\EmailAddress;
use App\Newsletter\Domain\ValueObject\OpaqueToken;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Uid\Ulid;

final class DailyReportRendererTest extends KernelTestCase
{
    public function test_email_has_list_unsubscribe_headers_and_two_parts(): void
    {
        self::bootKernel();
        $renderer = self::getContainer()->get(DailyReportRenderer::class);

        $sub = Subscriber::enrol(
            new Ulid(),
            EmailAddress::fromString('alice@example.com'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            new \DateTimeImmutable('+7 days'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            'rdp-api',
            new \DateTimeImmutable(),
        );

        $highlights = [new HighlightView('01', 'lemonde', null, 'A headline', '23 mai 2026', 124, 489, 'https://bsky.app/...')];

        $email = $renderer->render($sub, $highlights, new \DateTimeImmutable('2026-05-23'));
        $headers = $email->getHeaders();

        self::assertNotNull($headers->get('List-Unsubscribe'));
        self::assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')->getBodyAsString());
        self::assertSame('auto-generated', $headers->get('Auto-Submitted')->getBodyAsString());
    }

    /**
     * The pictures are new to a letter people already receive, so they are
     * off until asked for: the same issue, rendered either way.
     */
    private function letterShowing(bool $pictures): string
    {
        $renderer = new DailyReportRenderer(
            self::getContainer()->get(NewsletterConfig::class),
            $pictures,
        );

        $sub = Subscriber::enrol(
            new Ulid(),
            EmailAddress::fromString('alice@example.com'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            new \DateTimeImmutable('+7 days'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            'rdp-api',
            new \DateTimeImmutable(),
        );

        $shown = [[
            'thumb' => 'https://pictures.example/thumb.jpeg',
            'full' => 'https://pictures.example/full.jpeg',
            'alt' => 'une photographie',
            'kind' => 'picture',
            'width' => 1000,
            'height' => 666,
        ]];

        $highlights = [new HighlightView(
            '01', 'lemonde', null, 'A headline', '23 mai', 1, 2,
            'https://bsky.app/x', null, null, null, $shown,
        )];

        $email = $renderer->render($sub, $highlights, new \DateTimeImmutable('2026-05-23'));
        self::getContainer()->get(BodyRendererInterface::class)->render($email);

        return (string) $email->getHtmlBody();
    }

    public function test_the_letter_shows_a_post_s_picture_when_asked_to(): void
    {
        self::bootKernel();

        $html = $this->letterShowing(true);

        self::assertStringContainsString('https://pictures.example/thumb.jpeg', $html);
        self::assertStringContainsString('une photographie', $html);
    }

    public function test_the_letter_shows_no_picture_otherwise(): void
    {
        self::bootKernel();

        $html = $this->letterShowing(false);

        self::assertStringNotContainsString('pictures.example', $html);
    }

    public function test_a_letter_is_addressed_to_the_subscriber_it_is_for(): void
    {
        self::bootKernel();
        $renderer = self::getContainer()->get(DailyReportRenderer::class);

        $sub = Subscriber::enrol(
            new Ulid(),
            EmailAddress::fromString('someone@example.com'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            new \DateTimeImmutable('+7 days'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            'rdp-api',
            new \DateTimeImmutable(),
        );

        $email = $renderer->render($sub, [new HighlightView('01', 'lemonde', null, 'A headline', '23 mai', 1, 2, 'https://bsky.app/x')], new \DateTimeImmutable('2026-05-23'));

        self::assertSame(['someone@example.com'], array_map(static fn ($a) => $a->getAddress(), $email->getTo()));
    }

    public function test_the_us_letter_is_written_in_english(): void
    {
        self::bootKernel();
        $renderer = self::getContainer()->get(DailyReportRenderer::class);
        $highlights = [new HighlightView('01', 'nytimes.com', null, 'A headline', 'December 26, 2026', 1, 2, 'https://bsky.app/...')];

        $sub = Subscriber::enrol(
            new Ulid(),
            EmailAddress::fromString('reader@example.com'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            new \DateTimeImmutable('+7 days'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            'rdp-api',
            new \DateTimeImmutable(),
            Edition::UsMedia,
        );

        $email = $renderer->render($sub, $highlights, new \DateTimeImmutable('2026-12-26'));
        self::getContainer()->get(BodyRendererInterface::class)->render($email);

        $text = (string) $email->getTextBody();
        $html = (string) $email->getHtmlBody();

        // The date is spelled in English, not in French.
        self::assertSame('Revue de presse — December 26, 2026', $email->getSubject());
        self::assertStringContainsString('Top 10 posts by US newsrooms', $text);
        self::assertStringContainsString('Read the full review:', $text);
        self::assertStringContainsString('you subscribed to', $text);
        self::assertStringContainsString('Unsubscribe: ', $text);
        self::assertStringContainsString('revue-de-presse.org/en-US', $text);

        self::assertStringContainsString('lang="en"', $html);
        self::assertStringContainsString('Top 10 posts by US newsrooms', $html);
        self::assertStringContainsString('>Unsubscribe</a>', $html);

        // Nothing French survives in it.
        foreach (['les plus relay', 'abonn', 'Voir la revue', 'désabonner'] as $french) {
            self::assertStringNotContainsString($french, $text);
            self::assertStringNotContainsString($french, $html);
        }
    }

    public function test_each_edition_names_its_publishers_in_the_subject_and_the_body(): void
    {
        self::bootKernel();
        $renderer = self::getContainer()->get(DailyReportRenderer::class);
        $highlights = [new HighlightView('01', 'blast-info.fr', null, 'A headline', '23 mai 2026', 1, 2, 'https://bsky.app/...')];

        $render = static function (Edition $edition) use ($renderer, $highlights) {
            $sub = Subscriber::enrol(
                new Ulid(),
                EmailAddress::fromString('alice@example.com'),
                OpaqueToken::fromRawBytes(random_bytes(32)),
                new \DateTimeImmutable('+7 days'),
                OpaqueToken::fromRawBytes(random_bytes(32)),
                'rdp-api',
                new \DateTimeImmutable(),
                $edition,
            );

            $email = $renderer->render($sub, $highlights, new \DateTimeImmutable('2026-05-23'));
            self::getContainer()->get(BodyRendererInterface::class)->render($email);

            return $email;
        };

        $french = $render(Edition::FrenchMedia);
        self::assertSame('Revue de presse — 23 mai 2026', $french->getSubject());
        self::assertStringContainsString('des médias français', (string) $french->getTextBody());

        $coop = $render(Edition::CoopMedias);
        self::assertSame('Revue de presse Coop-médias — 23 mai 2026', $coop->getSubject());
        self::assertStringContainsString('des médias de Coop-médias', (string) $coop->getTextBody());
        self::assertStringContainsString("notre lettre d'information dédiée à Coop-médias (coop-medias.org)", (string) $coop->getTextBody());
        self::assertStringContainsString('des médias de Coop-médias', (string) $coop->getHtmlBody());

        $combined = $render(Edition::FrenchAndCoopMedias);
        self::assertSame('Revue de presse, médias français et Coop-médias — 23 mai 2026', $combined->getSubject());
        self::assertStringContainsString('des médias français et de Coop-médias', (string) $combined->getTextBody());
        self::assertStringContainsString("la lettre d'information des médias français et de Coop-médias", (string) $combined->getTextBody());
    }

    public function test_the_article_a_post_links_only_through_its_card_is_reachable_from_the_letter(): void
    {
        self::bootKernel();
        $renderer = self::getContainer()->get(DailyReportRenderer::class);

        $sub = Subscriber::enrol(
            new Ulid(),
            EmailAddress::fromString('reader@example.com'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            new \DateTimeImmutable('+7 days'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            'rdp-api',
            new \DateTimeImmutable(),
        );

        $highlights = [new HighlightView(
            '03',
            'alternatives-economiques.fr',
            null,
            'L’enseigne Grand Frais affiche une croissance inédite.',
            '28 décembre 2026 à 08:31',
            21,
            28,
            'https://bsky.app/profile/alternatives-economiques.fr/post/3n5pq3ky5aw2s',
            'https://www.altereco.media/izo',
            'Magasins Grand Frais : les coûts cachés de la perfection en rayon',
            'altereco.media',
        )];

        $email = $renderer->render($sub, $highlights, new \DateTimeImmutable('2026-12-28'));
        self::getContainer()->get(BodyRendererInterface::class)->render($email);

        $html = (string) $email->getHtmlBody();
        $text = (string) $email->getTextBody();

        self::assertStringContainsString('href="https://www.altereco.media/izo"', $html);
        self::assertStringContainsString('Magasins Grand Frais : les co', $html);
        self::assertStringContainsString('altereco.media', $html);
        self::assertStringContainsString('https://www.altereco.media/izo', $text);
    }

    public function test_a_post_with_no_card_adds_no_empty_link_to_the_letter(): void
    {
        self::bootKernel();
        $renderer = self::getContainer()->get(DailyReportRenderer::class);

        $sub = Subscriber::enrol(
            new Ulid(),
            EmailAddress::fromString('reader@example.com'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            new \DateTimeImmutable('+7 days'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            'rdp-api',
            new \DateTimeImmutable(),
        );

        $highlights = [new HighlightView('01', 'humanite.fr', null, 'Un titre', '28 décembre 2026', 1, 2, 'https://bsky.app/x')];

        $email = $renderer->render($sub, $highlights, new \DateTimeImmutable('2026-12-28'));
        self::getContainer()->get(BodyRendererInterface::class)->render($email);

        self::assertStringNotContainsString('card-link', (string) $email->getHtmlBody());
    }
}

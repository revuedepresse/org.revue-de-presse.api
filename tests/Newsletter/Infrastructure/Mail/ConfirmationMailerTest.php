<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Mail;

use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Domain\ValueObject\EmailAddress;
use App\Newsletter\Infrastructure\Mail\ConfirmationMailer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Mime\Email;

final class ConfirmationMailerTest extends KernelTestCase
{
    public function test_the_us_edition_is_asked_to_confirm_in_english(): void
    {
        $email = $this->sentFor(Edition::UsMedia);

        self::assertSame('Confirm your email address — Revue de presse', $email->getSubject());

        $text = (string) $email->getTextBody();
        $html = (string) $email->getHtmlBody();

        self::assertStringContainsString('One last step: confirm your email address', $text);
        self::assertStringContainsString('No letter is sent until your address is confirmed.', $text);
        self::assertStringContainsString('our daily letter on the US media', $text);
        self::assertStringContainsString('lang="en"', $html);
        self::assertStringContainsString('Confirm my email address', $html);

        self::assertStringNotContainsString('Bonjour', $html);
        self::assertStringNotContainsString('adresse e-mail en ouvrant', $text);
    }

    public function test_a_french_edition_is_still_asked_in_french(): void
    {
        $email = $this->sentFor(Edition::FrenchMedia);

        self::assertSame('Confirmez votre adresse e-mail — Revue de presse', $email->getSubject());
        self::assertStringContainsString('Une dernière étape', (string) $email->getTextBody());
        self::assertStringContainsString('lang="fr"', (string) $email->getHtmlBody());
    }

    public function test_two_editions_of_one_language_are_joined_in_that_language(): void
    {
        $email = $this->sentFor(Edition::FrenchMedia, Edition::CoopMedias);

        self::assertStringContainsString(' et ', (string) $email->getTextBody());
    }

    private function sentFor(Edition ...$editions): Email
    {
        self::bootKernel();
        $container = self::getContainer();

        $pairs = array_map(
            static fn(Edition $edition): array => [$edition, str_repeat('a', 43)],
            $editions,
        );

        $container->get(ConfirmationMailer::class)->sendForEditions(
            EmailAddress::fromString('reader@example.com'),
            $pairs,
        );

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email, 'no message was sent');
        $container->get(BodyRendererInterface::class)->render($email);

        return $email;
    }
}

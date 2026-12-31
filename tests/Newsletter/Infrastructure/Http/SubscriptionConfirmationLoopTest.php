<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Http;

use App\Newsletter\Domain\Entity\Subscriber;
use App\Newsletter\Domain\Repository\SubscriberRepository;
use App\Newsletter\Domain\Service\DailyHighlightsSource;
use App\Newsletter\Domain\Service\HighlightView;
use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Domain\ValueObject\EmailAddress;
use App\Newsletter\Domain\ValueObject\SubscriberStatus;
use App\Newsletter\Infrastructure\Doctrine\BootEncryptedStringType;
use App\Tests\Newsletter\Infrastructure\NewsletterSchema;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

/**
 * Whole double opt-in loop, as a visitor lives it:
 * sign up → "confirm your address" email → click its link → receive the daily letter.
 * Nothing is sent to an address that has not been confirmed.
 */
final class SubscriptionConfirmationLoopTest extends WebTestCase
{
    public function test_only_confirmed_addresses_receive_the_daily_letter(): void
    {
        $client = $this->client();

        // 1. Two visitors sign up from the website form.
        $aliceConfirmUrl = $this->signUpAndReadConfirmationLink($client, 'alice@revue-de-presse.org');
        $this->signUpAndReadConfirmationLink($client, 'bob@revue-de-presse.org');

        self::assertSame(SubscriberStatus::Pending, $this->find('alice@revue-de-presse.org')->status());
        self::assertSame(SubscriberStatus::Pending, $this->find('bob@revue-de-presse.org')->status());

        // 2. Before anyone confirms, the daily send reaches nobody.
        self::assertStringContainsString('0 sent, 0 failed, 0 skipped (already sent), 0 considered', $this->sendDaily($client));

        // 3. Alice clicks the link in her email; Bob never does.
        // Opening the link, as a mail filter does, confirms nothing.
        $client->request('GET', parse_url($aliceConfirmUrl, PHP_URL_PATH));
        self::assertResponseIsSuccessful();
        self::assertSame(SubscriberStatus::Pending, $this->find('alice@revue-de-presse.org')->status());
        $client->submitForm('Confirmer mon abonnement');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'adresse e-mail est confirmée');
        self::assertSame(SubscriberStatus::Active, $this->find('alice@revue-de-presse.org')->status());
        self::assertSame(SubscriberStatus::Pending, $this->find('bob@revue-de-presse.org')->status());

        // Clicking the same link again is harmless.
        $client->request('GET', parse_url($aliceConfirmUrl, PHP_URL_PATH));
        self::assertResponseIsSuccessful();
        self::assertSame(SubscriberStatus::Active, $this->find('alice@revue-de-presse.org')->status());

        // 4. The daily send now reaches Alice only.
        self::assertStringContainsString('1 sent, 0 failed, 0 skipped (already sent), 1 considered', $this->sendDaily($client));

        // 5. Running the same day's send again mails nobody a second copy.
        self::assertStringContainsString('0 sent, 0 failed, 1 skipped (already sent), 1 considered', $this->sendDaily($client));
    }

    public function test_each_edition_is_confirmed_and_sent_on_its_own(): void
    {
        $client = $this->client();

        // Alice signs up to both newsletters, and only confirms Coop-médias.
        $this->signUpAndReadConfirmationLink($client, 'alice@revue-de-presse.org');
        $coopConfirmUrl = $this->signUpAndReadConfirmationLink($client, 'alice@revue-de-presse.org', Edition::CoopMedias);

        $client->request('POST', parse_url($coopConfirmUrl, PHP_URL_PATH));
        self::assertResponseIsSuccessful();
        self::assertSame(SubscriberStatus::Pending, $this->find('alice@revue-de-presse.org')->status());
        self::assertSame(SubscriberStatus::Active, $this->find('alice@revue-de-presse.org', Edition::CoopMedias)->status());

        $display = $this->sendDaily($client);
        self::assertStringContainsString('fr: 0 sent, 0 failed, 0 skipped (already sent), 0 considered', $display);
        self::assertStringContainsString('coop-medias: 1 sent, 0 failed, 0 skipped (already sent), 1 considered', $display);
        self::assertStringContainsString('fr-coop-medias: 0 sent, 0 failed, 0 skipped (already sent), 0 considered', $display);
    }

    public function test_both_letters_are_asked_for_and_confirmed_at_once(): void
    {
        $client = $this->client();

        $client->request('POST', '/newsletter/subscribe', ['email' => 'alice@revue-de-presse.org', 'website' => '', 'edition' => 'both']);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringContainsString("la lettre d'information des médias français", (string) $email->getTextBody());
        self::assertStringContainsString("notre lettre d'information dédiée à Coop-médias (coop-medias.org)", (string) $email->getTextBody());

        self::assertSame(1, preg_match('#https?://\S+/newsletter/confirm/[A-Za-z0-9_-]{43}\?and=[A-Za-z0-9_-]{43}#', (string) $email->getTextBody(), $m));
        $client->request('GET', (string) parse_url($m[0], PHP_URL_PATH) . '?' . parse_url($m[0], PHP_URL_QUERY));
        $client->submitForm('Confirmer mon abonnement');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'adresse e-mail est confirmée');

        self::assertSame(SubscriberStatus::Active, $this->find('alice@revue-de-presse.org')->status());
        self::assertSame(SubscriberStatus::Active, $this->find('alice@revue-de-presse.org', Edition::CoopMedias)->status());
        self::assertFalse($this->find('alice@revue-de-presse.org')->unsubToken()->equals($this->find('alice@revue-de-presse.org', Edition::CoopMedias)->unsubToken()));

        // Two letters a day, each with its own unsubscribe link.
        $display = $this->sendDaily($client);
        self::assertStringContainsString('fr: 1 sent', $display);
        self::assertStringContainsString('coop-medias: 1 sent', $display);
    }

    public function test_tampered_confirmation_link_does_not_activate(): void
    {
        $client = $this->client();
        $url = $this->signUpAndReadConfirmationLink($client, 'alice@revue-de-presse.org');

        $path = (string) parse_url($url, PHP_URL_PATH);
        $tampered = substr($path, 0, -1) . (str_ends_with($path, 'A') ? 'B' : 'A');
        $client->request('POST', $tampered);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'plus valide');
        self::assertSame(SubscriberStatus::Pending, $this->find('alice@revue-de-presse.org')->status());
    }

    private function signUpAndReadConfirmationLink(KernelBrowser $client, string $address, Edition $edition = Edition::FrenchMedia): string
    {
        $client->request('POST', '/newsletter/subscribe', ['email' => $address, 'website' => '', 'edition' => $edition->value]);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Confirmez votre adresse e-mail');
        self::assertEmailCount(1);

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame($address, $email->getTo()[0]->getAddress());
        self::assertSame('Confirmez votre adresse e-mail — Revue de presse', $email->getSubject());
        self::assertEmailHtmlBodyContains($email, 'Confirmer mon adresse e-mail');

        self::assertSame(1, preg_match('#https?://\S+/newsletter/confirm/[A-Za-z0-9_-]{43}#', (string) $email->getTextBody(), $m));
        self::assertStringContainsString($m[0], (string) $email->getHtmlBody(), 'HTML and text parts carry the same link');

        return $m[0];
    }

    private function sendDaily(KernelBrowser $client): string
    {
        $tester = new CommandTester((new Application($client->getKernel()))->find('newsletter:send-daily'));
        $exit = $tester->execute(['--date' => '2026-05-22']);
        $display = $tester->getDisplay();
        self::assertSame(0, $exit, $display);

        return preg_replace('/\s+/', ' ', $display) ?? $display;
    }

    private function client(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->get(BootEncryptedStringType::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        NewsletterSchema::create($em);

        self::getContainer()->set(DailyHighlightsSource::class, new class implements DailyHighlightsSource {
            public function fetchTop10(\DateTimeImmutable $date, Edition $edition = Edition::FrenchMedia): array
            {
                return [new HighlightView('01', 'lemonde.fr', null, 'Une brève', '22 mai 2026', 1, 2, 'https://bsky.app/profile/lemonde.fr/post/1')];
            }
        });

        return $client;
    }

    private function find(string $address, Edition $edition = Edition::FrenchMedia): Subscriber
    {
        $sub = self::getContainer()->get(SubscriberRepository::class)
            ->findByEmailHash(EmailAddress::fromString($address)->hash(), $edition);
        self::assertNotNull($sub);

        return $sub;
    }
}

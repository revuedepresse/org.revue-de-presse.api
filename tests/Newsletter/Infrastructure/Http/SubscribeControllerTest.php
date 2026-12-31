<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Http;

use App\Newsletter\Domain\Entity\Subscriber;
use App\Newsletter\Domain\Repository\SubscriberRepository;
use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Domain\ValueObject\EmailAddress;
use App\Newsletter\Domain\ValueObject\OpaqueToken;
use App\Newsletter\Domain\ValueObject\SubscriberStatus;
use App\Newsletter\Infrastructure\Doctrine\BootEncryptedStringType;
use App\Tests\Newsletter\Infrastructure\NewsletterSchema;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Ulid;

final class SubscribeControllerTest extends WebTestCase
{
    public function test_valid_email_creates_pending_row_and_sends_confirmation(): void
    {
        $client = $this->client();
        $this->subscribe($client, 'alice@revue-de-presse.org');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'boîte de réception');
        self::assertEmailCount(1);

        $sub = $this->find('alice@revue-de-presse.org');
        self::assertNotNull($sub);
        self::assertSame(SubscriberStatus::Pending, $sub->status());
        self::assertSame('public-form', $sub->enrolledBy());
    }

    public function test_filled_honeypot_is_silently_ignored(): void
    {
        $client = $this->client();
        $this->subscribe($client, 'bot@revue-de-presse.org', website: 'https://spam.example');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'boîte de réception');
        self::assertEmailCount(0);
        self::assertNull($this->find('bot@revue-de-presse.org'));
    }

    public function test_invalid_email_is_rejected(): void
    {
        $client = $this->client();
        $this->subscribe($client, 'not-an-email');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'adresse');
        self::assertEmailCount(0);
    }

    public function test_address_that_can_never_receive_mail_is_rejected(): void
    {
        $client = $this->client();
        $this->subscribe($client, 'test@example.org');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'adresse');
        self::assertEmailCount(0);
        self::assertNull($this->find('test@example.org'));
    }

    public function test_active_subscriber_gets_same_page_and_no_email(): void
    {
        $client = $this->client();
        $repo = self::getContainer()->get(SubscriberRepository::class);
        $confirm = OpaqueToken::fromRawBytes(random_bytes(32));
        $sub = Subscriber::enrol(
            new Ulid(),
            EmailAddress::fromString('alice@revue-de-presse.org'),
            $confirm,
            new \DateTimeImmutable('+7 days'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            'rdp-api',
            new \DateTimeImmutable(),
        );
        $sub->confirm($confirm, new \DateTimeImmutable());
        $repo->save($sub);

        $this->subscribe($client, 'alice@revue-de-presse.org');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'boîte de réception');
        self::assertEmailCount(0);
    }

    public function test_confirmation_emails_per_address_are_capped(): void
    {
        $client = $this->client();
        for ($i = 0; $i < 3; $i++) {
            $this->subscribe($client, 'alice@revue-de-presse.org');
            self::assertEmailCount(1);
        }

        $this->subscribe($client, 'alice@revue-de-presse.org');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'boîte de réception');
        self::assertEmailCount(0);
    }

    public function test_sub_addresses_of_one_mailbox_share_its_cap(): void
    {
        $client = $this->client();
        foreach (['a', 'b', 'c'] as $tag) {
            $this->subscribe($client, sprintf('alice+%s@revue-de-presse.org', $tag));
            self::assertEmailCount(1);
        }

        $this->subscribe($client, 'alice+d@revue-de-presse.org');
        self::assertResponseIsSuccessful();
        self::assertEmailCount(0);
    }

    public function test_using_up_one_edition_leaves_the_others_open(): void
    {
        $client = $this->client();
        for ($i = 0; $i < 4; $i++) {
            $this->subscribe($client, 'alice@revue-de-presse.org');
        }
        self::assertEmailCount(0);

        $this->subscribe($client, 'alice@revue-de-presse.org', edition: 'coop-medias');
        self::assertEmailCount(1);
    }

    public function test_a_failed_send_answers_the_same_page(): void
    {
        $client = $this->client();
        self::getContainer()->set('mailer.mailer', new class implements \Symfony\Component\Mailer\MailerInterface {
            public function send(\Symfony\Component\Mime\RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): void
            {
                throw new \Symfony\Component\Mailer\Exception\TransportException('refused <alice@revue-de-presse.org>');
            }
        });

        $this->subscribe($client, 'alice@revue-de-presse.org');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'boîte de réception');
        self::assertEmailCount(0);
    }

    public function test_the_edition_field_picks_the_newsletter(): void
    {
        $client = $this->client();
        $this->subscribe($client, 'alice@revue-de-presse.org', edition: 'coop-medias');

        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        self::assertEmailTextBodyContains(self::getMailerMessage(), "Vous avez demandé à recevoir chaque matin notre lettre d'information dédiée à Coop-médias (coop-medias.org).");
        self::assertNull($this->find('alice@revue-de-presse.org'));
        self::assertSame(Edition::CoopMedias, $this->find('alice@revue-de-presse.org', Edition::CoopMedias)?->edition());
    }

    public function test_a_plus_address_is_accepted(): void
    {
        $client = $this->client();
        $this->subscribe($client, 'alice+news@revue-de-presse.org', edition: 'both');

        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('alice+news@revue-de-presse.org', $email->getTo()[0]->getAddress());
    }

    public function test_both_letters_take_one_confirmation_mail(): void
    {
        $client = $this->client();
        $this->subscribe($client, 'alice@revue-de-presse.org', edition: 'both');

        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        self::assertSame(Edition::FrenchMedia, $this->find('alice@revue-de-presse.org')?->edition());
        self::assertSame(Edition::CoopMedias, $this->find('alice@revue-de-presse.org', Edition::CoopMedias)?->edition());
    }

    public function test_the_combined_letter_is_one_subscription(): void
    {
        $client = $this->client();
        $this->subscribe($client, 'alice@revue-de-presse.org', edition: 'fr-coop-medias');

        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        self::assertEmailTextBodyContains(self::getMailerMessage(), "la lettre d'information des médias français et de Coop-médias");
        self::assertSame(Edition::FrenchAndCoopMedias, $this->find('alice@revue-de-presse.org', Edition::FrenchAndCoopMedias)?->edition());
        self::assertNull($this->find('alice@revue-de-presse.org'));
        self::assertNull($this->find('alice@revue-de-presse.org', Edition::CoopMedias));
    }

    public function test_unknown_edition_is_rejected(): void
    {
        $client = $this->client();
        $this->subscribe($client, 'alice@revue-de-presse.org', edition: '../etc');

        self::assertResponseStatusCodeSame(422);
        // The address is fine: the page must not say otherwise.
        self::assertSelectorTextContains('body', "Cette lettre n'est pas disponible");
        self::assertSelectorTextNotContains('body', 'ne semble pas valide');
        self::assertEmailCount(0);
        self::assertNull($this->find('alice@revue-de-presse.org'));
    }

    public function test_a_us_sign_up_is_answered_in_english(): void
    {
        $client = $this->client();
        $client->request('POST', '/newsletter/subscribe', ['email' => 'reader@revue-de-presse.org', 'edition' => 'us']);

        $html = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('Confirm your email address', $html);
        self::assertStringContainsString('lang="en"', $html);
        self::assertStringContainsString('/en-US/daily-newsletter', $html);
        self::assertStringNotContainsString('Confirmez votre adresse', $html);
    }

    public function test_a_french_sign_up_is_still_answered_in_french(): void
    {
        $client = $this->client();
        $client->request('POST', '/newsletter/subscribe', ['email' => 'lecteur@revue-de-presse.org', 'edition' => 'fr']);

        $html = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('Confirmez votre adresse e-mail', $html);
        self::assertStringContainsString('lang="fr"', $html);
    }

    // An address that cannot be read still gets an answer it can read.
    public function test_an_invalid_us_address_is_refused_in_english(): void
    {
        $client = $this->client();
        $client->request('POST', '/newsletter/subscribe', ['email' => 'not-an-address', 'edition' => 'us']);

        $html = (string) $client->getResponse()->getContent();

        self::assertSame(422, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('does not look valid', $html);
        self::assertStringNotContainsString('ne semble pas valide', $html);
    }

    public function test_get_redirects_to_the_signup_page(): void
    {
        $client = $this->client();
        $client->request('GET', '/newsletter/subscribe');

        self::assertResponseRedirects('https://revue-de-presse.org/lettre-quotidienne');
    }

    private function client(): KernelBrowser
    {
        $client = self::createClient();
        // Keep the in-memory database and array-backed rate limiters alive
        // across requests within one test.
        $client->disableReboot();
        self::getContainer()->get(BootEncryptedStringType::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        NewsletterSchema::create($em);
        return $client;
    }

    private function subscribe(KernelBrowser $client, string $email, string $website = '', ?string $edition = null): void
    {
        $fields = ['email' => $email, 'website' => $website];
        if ($edition !== null) {
            $fields['edition'] = $edition;
        }
        $client->request('POST', '/newsletter/subscribe', $fields);
    }

    private function find(string $email, Edition $edition = Edition::FrenchMedia): ?Subscriber
    {
        $repo = self::getContainer()->get(SubscriberRepository::class);
        return $repo->findByEmailHash(EmailAddress::fromString($email)->hash(), $edition);
    }
}

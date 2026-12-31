<?php
declare(strict_types=1);

namespace App\Tests\Security\Infrastructure\Http;

use App\Membership\Domain\Entity\Member;
use App\NewsReview\Infrastructure\Database\DbalVettedAccountStore;
use App\Tests\NewsReview\Infrastructure\Database\SocialAccountSqlite;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Both tokens below resolve to the same member row, so only the way each was
 * obtained can tell them apart.
 */
#[Group('http')]
final class WritesReservedToMembersTest extends WebTestCase
{
    use SocialAccountSqlite;

    private const SECRET = 'dummy-test-secret';

    private KernelBrowser $client;
    private Connection $accounts;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $schemaTool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $member = new Member();
        $member->apiKey = self::SECRET;
        $member->setEnabled(true);
        $member->setUsername('test-user');
        $em->persist($member);
        $em->flush();
        self::assertSame($_SERVER['DEVICE_MEMBER_ID'] ?? $_ENV['DEVICE_MEMBER_ID'], (string) $member->getId());

        $this->accounts = $this->socialAccountDatabase();
        static::getContainer()->set(DbalVettedAccountStore::class, new DbalVettedAccountStore($this->accounts));
    }

    public function test_a_member_token_records_a_verdict(): void
    {
        $this->postVerdict($this->memberToken(), 'official_account');

        self::assertResponseIsSuccessful();
        self::assertSame(['official_account'], $this->recordedUsernames());
        self::assertSame(1, (int) $this->accounts->fetchOne('SELECT recorded_by FROM social_account'));
    }

    public function test_a_device_token_cannot_replace_a_recorded_account(): void
    {
        $this->postVerdict($this->memberToken(), 'official_account');
        $this->postVerdict($this->deviceToken(), 'impostor');

        self::assertResponseStatusCodeSame(403);
        self::assertSame(['official_account'], $this->recordedUsernames());
    }

    public function test_no_token_cannot_record_a_verdict(): void
    {
        $this->postVerdict(null, 'impostor');

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->recordedUsernames());
    }

    public function test_a_device_token_still_reads(): void
    {
        $token = $this->deviceToken();

        foreach (['/api/vetted-accounts', '/api/publisher-lists'] as $path) {
            $this->client->request('GET', $path, server: self::headers($token));
            self::assertResponseIsSuccessful($path);
        }
    }

    public function test_a_device_token_cannot_exchange_a_tiktok_code(): void
    {
        $this->client->request(
            'POST',
            '/api/tiktok/oauth/exchange',
            server: self::headers($this->deviceToken()),
            content: '{}',
        );

        self::assertResponseStatusCodeSame(403);
    }

    private function postVerdict(?string $token, string $username): void
    {
        $this->client->request(
            'POST',
            '/api/vetted-accounts',
            server: self::headers($token),
            content: json_encode([
                'judgedBy' => 'a run',
                'verdicts' => [[
                    'publisherHandle' => 'one.example',
                    'username'        => $username,
                    'official'        => true,
                    'evidenceUrl'     => 'https://publisher.example/contact',
                    'reason'          => 'linked from the publisher',
                ]],
            ], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return list<string>
     */
    private function recordedUsernames(): array
    {
        return $this->accounts->fetchFirstColumn('SELECT username FROM social_account');
    }

    private function memberToken(): string
    {
        $this->client->request(
            'POST',
            '/api/token',
            server: ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode(':' . self::SECRET)],
        );

        return $this->answer()['access_token'];
    }

    private function deviceToken(): string
    {
        $this->client->request(
            'POST',
            '/api/device-tokens',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"platform":"desktop","appVersion":"22","installId":"probe-0001"}',
        );

        return $this->answer()['token'];
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(): array
    {
        self::assertResponseStatusCodeSame(201);

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, string>
     */
    private static function headers(?string $token): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        return $token === null ? $headers : $headers + ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }
}

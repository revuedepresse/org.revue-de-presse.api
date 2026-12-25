<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\ApiPlatform\State;

use App\Membership\Domain\Entity\Member;
use App\NewsReview\Domain\Snapshot\PublisherList;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * @group http
 */
class PublisherListsResourceTest extends WebTestCase
{
    private const SECRET = 'dummy-test-secret';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->catchExceptions(true);
        $this->client->disableReboot();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $schemaTool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        if ($metadata !== []) {
            $schemaTool->dropSchema($metadata);
            $schemaTool->createSchema($metadata);
        }

        $member = new Member();
        $member->apiKey = self::SECRET;
        $member->setEnabled(true);
        $member->setUsername('test-user');
        $em->persist($member);
        $em->flush();
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $this->client->request('GET', '/api/publisher-lists');
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function test_the_catalogue_names_every_list_this_api_serves(): void
    {
        $body = $this->catalogue();

        $uids = array_column($body['member'], 'uid');
        $ids  = array_column($body['member'], 'id');

        self::assertCount(count(PublisherList::cases()), $body['member']);
        foreach (PublisherList::cases() as $list) {
            self::assertContains($list->uid(), $uids);
            self::assertContains($list->value, $ids);
        }
    }

    public function test_a_uid_in_the_catalogue_is_one_the_highlights_route_accepts(): void
    {
        $body = $this->catalogue();
        $bearer = $this->mintToken();

        foreach (array_column($body['member'], 'uid') as $uid) {
            $this->client->request(
                'GET',
                '/api/highlights?startDate=2026-05-01&endDate=2026-05-01&includeRetweets=0&list=' . rawurlencode((string) $uid),
                server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $bearer, 'HTTP_ACCEPT' => 'application/ld+json'],
            );
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), sprintf('uid %s was refused', $uid));
        }
    }

    public function test_the_catalogue_states_which_list_answers_when_none_is_named(): void
    {
        $body = $this->catalogue();

        $byDefault = array_values(array_filter($body['member'], static fn (array $l): bool => $l['default'] === true));

        self::assertCount(1, $byDefault, 'Exactly one list answers a request that names none.');
        self::assertSame(PublisherList::FrenchMedia->uid(), $byDefault[0]['uid']);
    }

    /**
     * @return array{member: list<array<string, mixed>>}
     */
    private function catalogue(): array
    {
        $bearer = $this->mintToken();
        $this->client->request(
            'GET',
            '/api/publisher-lists',
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $bearer, 'HTTP_ACCEPT' => 'application/ld+json'],
        );

        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode(), $response->getContent() ?: 'no body');

        /** @var array{member: list<array<string, mixed>>} $body */
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }

    private function mintToken(): string
    {
        $this->client->request(
            'POST',
            '/api/token',
            server: ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode(':' . self::SECRET)],
        );
        $status = $this->client->getResponse()->getStatusCode();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        if (!isset($body['access_token'])) {
            self::fail(sprintf('Mint failed with status %d, body: %s', $status, json_encode($body)));
        }

        return $body['access_token'];
    }
}

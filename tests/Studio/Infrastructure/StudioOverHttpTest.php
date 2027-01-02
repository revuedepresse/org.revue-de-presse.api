<?php
declare(strict_types=1);

namespace App\Tests\Studio\Infrastructure;

use App\Membership\Domain\Entity\Member;
use App\Studio\Domain\Posts;
use App\Studio\Infrastructure\Database\StudioSchema;
use App\Studio\Infrastructure\Media\Videos;
use App\Tests\Studio\StudioHarness;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use App\Studio\Domain\StudioRefusal;
use App\Studio\Infrastructure\Http\SiteProof;
use App\Studio\Infrastructure\Http\StudioCaller;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class StudioOverHttpTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $bearer;
    private Connection $db;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $tool = new SchemaTool($em);
        $tool->dropSchema($em->getMetadataFactory()->getAllMetadata());
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
        $member = new Member();
        $member->apiKey = 'secret';
        $member->setEnabled(true);
        $member->setUsername('site');
        $em->persist($member);
        $em->flush();
        $this->db = $em->getConnection();
        foreach (StudioSchema::CREATED as $statement) {
            $this->db->executeStatement($statement);
        }
        static::getContainer()->set(Posts::class, new StudioHarness());

        $this->client->request('POST', '/api/token', server: ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode(':secret')]);
        $this->bearer = $this->said()['access_token'];
    }

    public static function routes(): iterable
    {
        foreach ([
            'GET /account', 'GET /posts', 'POST /renders', 'GET /renders/latest', 'GET /publications',
            'POST /publications', 'GET /tiktok/creator', 'POST /tiktok/connection', 'DELETE /tiktok/connection',
        ] as $route) {
            yield $route => explode(' ', $route);
        }
    }

    #[DataProvider('routes')]
    public function test_nobody_is_answered_without_a_session(string $method, string $path): void
    {
        $this->ask($method, $path);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame(['code' => 'signed-out'], $this->said());
    }

    public function test_the_site_opens_a_session_and_the_session_names_its_account(): void
    {
        $token = $this->open();
        $this->ask('GET', '/account', session: $token);

        self::assertSame(['did' => StudioHarness::ME, 'handle' => 'me.example', 'tiktok' => false], $this->said());

        $this->ask('DELETE', '/sessions', session: $token);
        $this->ask('GET', '/account', session: $token);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function test_without_a_bearer_no_session_is_opened(): void
    {
        $this->client->request('POST', '/api/studio/sessions', content: '{}');
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function test_an_installed_app_opens_no_session(): void
    {
        $this->client->request('POST', '/api/device-tokens', server: ['CONTENT_TYPE' => 'application/json'], content: '{"platform":"desktop","appVersion":"22","installId":"probe-0001"}');
        $this->bearer = $this->said()['token'];
        $this->ask('POST', '/sessions', self::signed(StudioHarness::ME, time() + 60));

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public static function unproven(): iterable
    {
        $good = static fn (): array => self::signed(StudioHarness::ME, time() + 60);
        yield 'nothing to show' => [static fn (): array => array_diff_key($good(), ['until' => 0, 'proof' => 0])];
        yield 'the proof of somebody else' => [static fn (): array => [...$good(), 'did' => StudioHarness::OTHER]];
        yield 'another handle' => [static fn (): array => [...$good(), 'handle' => 'other.example']];
        yield 'an hour it was not signed for' => [static fn (): array => [...$good(), 'until' => time() + 90]];
        yield 'another key' => [static fn (): array => self::signed(StudioHarness::ME, time() + 60, 'secret')];
        yield 'a proof that has lapsed' => [static fn (): array => self::signed(StudioHarness::ME, time() - 1)];
        yield 'a proof meant to last' => [static fn (): array => self::signed(StudioHarness::ME, time() + 3_600)];
    }

    #[DataProvider('unproven')]
    public function test_a_member_key_alone_opens_no_session(\Closure $body): void
    {
        $this->ask('POST', '/sessions', $body());

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM studio_session'));
    }

    public function test_an_unset_site_key_opens_nothing(): void
    {
        $until = time() + 60;
        $proof = hash_hmac('sha256', "studio session\nd\nh\n$until", '');

        self::assertFalse((new SiteProof('', new NativeClock()))->holds('d', 'h', $until, $proof));
    }

    public function test_only_the_worker_takes_videos_and_it_reaches_nothing_else(): void
    {
        $id = '019b0000-0000-7000-8000-000000000001';
        $jobs = [['POST', '/jobs/claim'], ['PUT', "/jobs/$id/video"], ['POST', "/jobs/$id/failure"]];
        foreach ($jobs as [$method, $path]) {
            $this->ask($method, $path);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $path);
        }

        $token = $this->open();
        $this->bearer = 'the-worker-key';
        $this->ask('POST', '/sessions', self::signed(StudioHarness::ME, time() + 60));
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        foreach (self::routes() as [$method, $path]) {
            $this->ask($method, $path, session: $token);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $path);
        }
        foreach (['/api/highlights', '/api/vetted-accounts'] as $path) {
            $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer the-worker-key']);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $path);
        }
    }

    public function test_a_video_is_made_handed_back_and_served_in_parts(): void
    {
        $token = $this->open();
        $id = $this->db->transactional(function (): string {
            $this->db->insert('studio_render', [
                'id' => '019b0000-0000-7000-8000-000000000001', 'did' => StudioHarness::ME, 'list' => 'fr', 'day' => '2027-01-01',
                'days' => 1, 'cards' => '[{"text":"é"}]', 'state' => 'queued', 'created_at' => time(),
            ]);

            return '019b0000-0000-7000-8000-000000000001';
        });

        $site = $this->bearer;
        $this->bearer = 'the-worker-key';
        $this->ask('POST', '/jobs/claim');
        $job = $this->said();
        self::assertSame(['id' => $id, 'claim' => $job['claim'], 'cards' => [['text' => 'é']]], $job);
        $this->ask('POST', '/jobs/claim');
        self::assertSame(204, $this->client->getResponse()->getStatusCode());

        $film = (string) stream_get_contents(StudioHarness::film());
        $this->client->request('PUT', "/api/studio/jobs/$id/video", server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->bearer, 'HTTP_X_STUDIO_CLAIM' => $job['claim'], 'CONTENT_TYPE' => 'video/mp4'], content: $film);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        $this->bearer = $site;
        $this->ask('GET', "/renders/$id", session: $token);
        $video = (string) parse_url((string) $this->said()['video'], PHP_URL_PATH);
        $this->client->request('GET', $video, server: ['HTTP_RANGE' => 'bytes=4-7']);
        $served = $this->client->getResponse();
        self::assertSame(206, $served->getStatusCode());
        self::assertSame('video/mp4', $served->headers->get('Content-Type'));
        self::assertSame('ftyp', $this->client->getInternalResponse()->getContent());

        static::getContainer()->get(Videos::class)->drop(basename($video, '.mp4'));
        $this->client->request('GET', $video);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function test_one_person_reading_too_much_leaves_the_others_alone(): void
    {
        $studio = new StudioHarness();
        $readings = new RateLimiterFactory(['id' => 'readings', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '1 minute'], new InMemoryStorage());
        $caller = new StudioCaller($studio->sessions, $studio->accounts, $readings);
        $of = static function (string $did) use ($studio): Request {
            $request = new Request();
            $request->headers->set(StudioCaller::HEADER, $studio->sessions->open($did, 'x.example'));

            return $request;
        };
        $caller->didReadingPosts($of(StudioHarness::ME));
        $caller->didReadingPosts($of(StudioHarness::ME));
        try {
            $caller->didReadingPosts($of(StudioHarness::ME));
            self::fail('a third reading was allowed');
        } catch (StudioRefusal $refusal) {
            self::assertSame(['busy', 429], [$refusal->reason, $refusal->status]);
        }
        self::assertSame(StudioHarness::OTHER, $caller->didReadingPosts($of(StudioHarness::OTHER)));
    }

    /** @return array<string, mixed> */
    private static function signed(string $did, int $until, string $key = 'the-site-key'): array
    {
        $proof = hash_hmac('sha256', "studio session\n$did\nme.example\n$until", $key);

        return ['did' => $did, 'handle' => 'me.example', 'until' => $until, 'proof' => $proof];
    }

    private function open(): string
    {
        $this->ask('POST', '/sessions', self::signed(StudioHarness::ME, time() + 60));
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return $this->said()['token'];
    }

    private function ask(string $method, string $path, array $body = [], string $session = ''): void
    {
        $this->client->request($method, '/api/studio' . $path, server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->bearer,
            'HTTP_X_STUDIO_SESSION' => $session,
            'CONTENT_TYPE' => 'application/json',
        ], content: (string) json_encode($body));
    }

    private function said(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }
}

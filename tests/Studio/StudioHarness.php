<?php
declare(strict_types=1);

namespace App\Tests\Studio;

use App\Newsletter\Infrastructure\Crypto\StaticEncryptionKey;
use App\NewsReview\Domain\Publication\LinkCard;
use App\NewsReview\Domain\Publication\LinkCards;
use App\NewsReview\Domain\Snapshot\CurrentDayReader;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;
use App\Studio\Domain\OwnPost;
use App\Studio\Domain\Posts;
use App\Studio\Infrastructure\Database\Accounts;
use App\Studio\Infrastructure\Database\Publications;
use App\Studio\Infrastructure\Database\Renders;
use App\Studio\Infrastructure\Database\Sessions;
use App\Studio\Infrastructure\Database\StudioSchema;
use App\Studio\Infrastructure\Media\Videos;
use App\Studio\Infrastructure\Publisher;
use App\Studio\Infrastructure\Ranking\RankedStories;
use App\Studio\Infrastructure\Selection;
use App\Studio\Infrastructure\TikTok\Connections;
use App\Studio\Infrastructure\TikTok\TikTok;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The whole studio on an in-memory database, a clock that is told the time,
 * a Bluesky that is a list of posts and a TikTok that notes what it is asked.
 */
final class StudioHarness implements Posts, SnapshotReader, CurrentDayReader, LinkCards
{
    public const ME = 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa';
    public const OTHER = 'did:plc:bbbbbbbbbbbbbbbbbbbbbbbb';

    public Connection $db;
    public MockClock $clock;
    public Accounts $accounts;
    public Sessions $sessions;
    public Videos $videos;
    public Renders $renders;
    public Publications $publications;
    public Selection $selection;
    public TikTok $tiktok;
    public Connections $connections;
    public Publisher $publisher;
    public string $directory;

    /** @var array<string, OwnPost> */
    public array $posts = [];
    /** @var list<array{path: string, body: mixed}> */
    public array $asked = [];
    /** @var array<string, MockResponse|\Closure> answers other than the usual one, by path */
    public array $answers = [];

    public function __construct(string $now = '2027-01-02 10:00:00 UTC')
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (StudioSchema::CREATED as $statement) {
            $this->db->executeStatement($statement);
        }
        $this->clock = new MockClock($now);
        $this->directory = sys_get_temp_dir() . '/studio-' . bin2hex(random_bytes(6));

        $this->accounts = new Accounts($this->db, new StaticEncryptionKey(base64_encode(str_repeat('k', 32))), $this->clock);
        $this->sessions = new Sessions($this->db, $this->accounts, $this->clock);
        $this->videos = new Videos($this->directory, 'https://api.example.org');
        $this->renders = new Renders($this->db, $this->videos, $this->clock);
        $this->publications = new Publications($this->db, $this->clock);
        $this->selection = new Selection($this, new RankedStories($this, $this, $this, $this->clock), $this->clock);
        $this->tiktok = new TikTok(new MockHttpClient($this->answer(...)), 'key', 'secret');
        $this->connections = new Connections($this->accounts, $this->publications, $this->renders, $this->tiktok, new LockFactory(new InMemoryStore()), $this->clock);
        $this->publisher = new Publisher($this->accounts, $this->publications, $this->renders, $this->videos, $this->selection, $this->connections, $this->tiktok, $this->clock, new NullLogger());

        $this->accounts->greet(self::ME, 'me.example');
        $this->accounts->greet(self::OTHER, 'other.example');
        for ($i = 1; $i <= 12; $i++) {
            $this->write($i);
        }
    }

    public function write(int $i, string $did = self::ME, string $cid = 'cid', array $record = [], array $view = []): OwnPost
    {
        $post = OwnPost::fromView([
            'uri' => "at://$did/app.bsky.feed.post/$i",
            'cid' => $cid . $i,
            'author' => ['did' => $did, 'handle' => 'me.example', 'displayName' => 'Me'],
            'record' => [
                'text' => "My words $i",
                'createdAt' => '2027-01-01T12:00:00Z',
                'embed' => ['record' => ['uri' => 'at://outlet/app.bsky.feed.post/' . (1 + $i % 10)]],
                ...$record,
            ],
            ...$view,
        ]);
        \assert($post !== null);

        return $this->posts[$post->uri] = $post;
    }

    /** @return list<string> */
    public function uris(int $count, string $did = self::ME): array
    {
        return array_map(static fn (int $i): string => "at://$did/app.bsky.feed.post/$i", range(1, $count));
    }

    /** @return string the id of a video ready to be posted */
    public function video(string $did = self::ME): string
    {
        $cards = $this->selection->cards(self::ME, '2027-01-01', 1, PublisherList::FrenchMedia, $this->uris(6), false);
        $id = $this->renders->ask($did, 'fr', '2027-01-01', 1, $cards);
        $this->renders->deliver($id, $this->renders->claim()['claim'] ?? '', self::film());

        return $id;
    }

    public static function tiktokOf(string $did): string
    {
        return 'open-' . $did;
    }

    public function connect(string $did = self::ME, int $seconds = 86_400): void
    {
        $this->accounts->keepTokens($did, self::tiktokOf($did), 'access-1', 'refresh-1', $this->clock->now()->getTimestamp() + $seconds);
    }

    /** @return resource */
    public static function film()
    {
        $film = fopen('php://memory', 'w+b');
        \assert($film !== false);
        fwrite($film, "\0\0\0\x18ftypisom" . str_repeat('x', 2_000));
        rewind($film);

        return $film;
    }

    public function stateOf(string $id): string
    {
        return (string) $this->db->fetchOne('SELECT state FROM studio_publication WHERE id = ?', [$id]);
    }

    public function reasonOf(string $id): ?string
    {
        return $this->db->fetchOne('SELECT reason FROM studio_publication WHERE id = ?', [$id]) ?: null;
    }

    public function timesAsked(string $path): int
    {
        return count(array_filter($this->asked, static fn (array $call): bool => $call['path'] === $path));
    }

    public function __destruct()
    {
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        @rmdir($this->directory);
    }

    private function answer(string $method, string $url, array $options): MockResponse
    {
        $path = trim(substr($url, strlen('https://open.tiktokapis.com/v2/')), '/');
        $body = $options['body'] ?? '';
        $read = json_decode((string) $body, true);
        if ($read === null) {
            parse_str((string) $body, $read);
        }
        $this->asked[] = ['path' => $path, 'body' => $read];

        $answer = $this->answers[$path] ?? null;
        if ($answer instanceof \Closure) {
            return $answer();
        }

        return $answer ?? self::json(match ($path) {
            'post/publish/creator_info/query' => ['data' => self::creator(), 'error' => ['code' => 'ok']],
            'post/publish/video/init' => ['data' => ['publish_id' => 'pub-1'], 'error' => ['code' => 'ok']],
            'post/publish/status/fetch' => ['data' => ['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [7512345678901234567]], 'error' => ['code' => 'ok']],
            'oauth/token' => ['open_id' => isset($read['refresh_token']) ? self::tiktokOf(self::ME) : 'open-1', 'access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 86_400, 'scope' => 'user.info.basic,video.publish'],
            default => [],
        });
    }

    public static function creator(array $other = []): array
    {
        return [
            'creator_nickname' => 'Me', 'creator_username' => 'me', 'creator_avatar_url' => null,
            'privacy_level_options' => ['PUBLIC_TO_EVERYONE', 'SELF_ONLY'],
            'comment_disabled' => false, 'duet_disabled' => false, 'stitch_disabled' => false,
            'max_video_post_duration_sec' => 300, ...$other,
        ];
    }

    public static function json(array $said, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($said, JSON_THROW_ON_ERROR), ['http_code' => $status]);
    }

    public function by(string $did, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return array_values(array_filter($this->posts, static fn (OwnPost $post): bool => $post->at >= $from && $post->at < $to));
    }

    public function named(array $uris): array
    {
        return array_intersect_key($this->posts, array_flip($uris));
    }

    public function read(string $date, PublisherList|string $list = PublisherList::FrenchMedia, Ranking $ranking = Ranking::FirstSighting): array
    {
        return array_map(static fn (int $i): array => [
            'publication_id' => 'at://outlet/app.bsky.feed.post/' . $i, 'screen_name' => 'outlet.fr',
        ], range(1, 10));
    }

    public function of(array $publicationIds): array
    {
        return ['at://outlet/app.bsky.feed.post/1' => new LinkCard('https://www.outlet.fr/a-story/', 'A headline')];
    }
}

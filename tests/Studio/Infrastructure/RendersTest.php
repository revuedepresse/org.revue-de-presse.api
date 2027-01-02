<?php
declare(strict_types=1);

namespace App\Tests\Studio\Infrastructure;

use App\NewsReview\Domain\Snapshot\PublisherList;
use App\Studio\Domain\StudioRefusal;
use App\Tests\Studio\StudioHarness;
use PHPUnit\Framework\TestCase;

final class RendersTest extends TestCase
{
    private const ME = StudioHarness::ME;
    private const OTHER = StudioHarness::OTHER;

    private StudioHarness $studio;

    protected function setUp(): void
    {
        $this->studio = new StudioHarness();
    }

    public function test_a_session_lasts_a_day_and_its_token_is_not_kept(): void
    {
        $token = $this->studio->sessions->open(self::ME, 'renamed.example');

        self::assertSame(self::ME, $this->studio->sessions->accountOf($token));
        self::assertSame('renamed.example', $this->studio->accounts->handleOf(self::ME));
        self::assertNotContains($token, $this->studio->db->fetchFirstColumn('SELECT token_hash FROM studio_session'));

        $this->studio->clock->sleep(86_400);
        self::assertNull($this->studio->sessions->accountOf($token));
    }

    public function test_a_closed_session_names_nobody(): void
    {
        $token = $this->studio->sessions->open(self::ME, 'me.example');
        $this->studio->sessions->close($token);

        self::assertNull($this->studio->sessions->accountOf($token));
    }

    public function test_a_barred_account_opens_no_session(): void
    {
        $this->studio->db->update('studio_account', ['barred' => 1], ['did' => self::ME]);

        $this->refuses('barred', fn () => $this->studio->sessions->open(self::ME, 'me.example'));
    }

    public function test_it_takes_six_to_ten_posts_in_the_order_asked(): void
    {
        $uris = array_reverse($this->studio->uris(10));

        self::assertSame($uris, array_column($this->cards($uris), 'uri'));
        $this->refuses('too-few-posts', fn () => $this->cards($this->studio->uris(5)));
        $this->refuses('too-few-posts', fn () => $this->cards(array_fill(0, 8, $uris[0])));
        $this->refuses('too-many-posts', fn () => $this->cards($this->studio->uris(11)));
        $this->refuses('bad-request', fn () => $this->cards([1, 2, 3, 4, 5, 6]));
    }

    public function test_it_offers_the_posts_of_every_day_added(): void
    {
        $this->studio->write(1, record: ['createdAt' => '2026-12-27T12:00:00Z']);
        $offered = fn (int $days): array => array_map(
            static fn (array $pair): string => $pair['post']->uri,
            $this->studio->selection->offered(self::ME, '2027-01-01', $days, PublisherList::FrenchMedia)['matched'],
        );

        self::assertNotContains($this->studio->uris(1)[0], $offered(1));
        self::assertCount(11, $offered(1));
    }

    public function test_it_refuses_a_post_of_someone_else_however_it_is_named(): void
    {
        $theirs = $this->studio->write(1, self::OTHER)->uri;

        $this->refuses('not-your-post', fn () => $this->cards([$theirs, ...$this->studio->uris(6)]));
    }

    public function test_it_refuses_a_post_that_is_gone(): void
    {
        $uris = $this->studio->uris(6);
        unset($this->studio->posts[$uris[2]]);

        $this->refuses('not-your-post', fn () => $this->cards($uris));
    }

    public function test_pictures_wait_for_their_owner_to_say_so(): void
    {
        $this->studio->write(1, view: ['embed' => ['images' => [['fullsize' => 'https://cdn.bsky.app/img/a', 'alt' => '']]]]);
        $uris = $this->studio->uris(6);

        self::assertSame([], $this->cards($uris)[0]['pictures']);
        self::assertCount(1, $this->studio->selection->cards(self::ME, '2027-01-01', 1, PublisherList::FrenchMedia, $uris, true)[0]['pictures']);
    }

    public function test_one_video_waits_at_a_time_and_five_are_made_a_day(): void
    {
        $this->studio->renders->ask(self::ME, 'fr', '2027-01-01', 1, []);
        $this->refuses('render-pending', fn () => $this->studio->renders->ask(self::ME, 'fr', '2027-01-01', 1, []));
        $job = $this->studio->renders->claim();
        $this->studio->renders->fail($job['id'] ?? '', $job['claim'] ?? '');

        for ($i = 0; $i < 4; $i++) {
            $this->studio->video();
        }
        $this->refuses('daily-limit', fn () => $this->studio->renders->ask(self::ME, 'fr', '2027-01-01', 1, []));

        $this->studio->clock->modify('2027-01-02 23:00:01 UTC');
        self::assertNotSame('', $this->studio->renders->ask(self::ME, 'fr', '2027-01-01', 1, []));
    }

    public function test_past_twenty_waiting_it_is_busy(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->studio->accounts->greet("did:plc:$i", 'x.example');
            $this->studio->renders->ask("did:plc:$i", 'fr', '2027-01-01', 1, []);
        }

        $this->refuses('busy', fn () => $this->studio->renders->assertRoomFor(self::ME));
    }

    public function test_one_video_is_made_at_a_time_oldest_first(): void
    {
        $first = $this->studio->renders->ask(self::ME, 'fr', '2027-01-01', 1, []);
        $this->studio->clock->sleep(1);
        $second = $this->studio->renders->ask(self::OTHER, 'fr', '2027-01-01', 1, []);

        self::assertSame(2, $this->studio->renders->placeOf($this->studio->renders->of(self::OTHER, $second)));
        $job = $this->studio->renders->claim();
        self::assertSame($first, $job['id'] ?? null);
        self::assertNull($this->studio->renders->claim());

        $this->studio->renders->deliver($first, $job['claim'], StudioHarness::film());
        self::assertSame($second, $this->studio->renders->claim()['id'] ?? null);
    }

    public function test_a_video_left_unmade_is_tried_once_more(): void
    {
        $id = $this->studio->renders->ask(self::ME, 'fr', '2027-01-01', 1, []);
        $this->studio->renders->claim();

        $this->studio->clock->sleep(901);
        self::assertSame($id, $this->studio->renders->claim()['id'] ?? null);
        $this->studio->clock->sleep(901);
        self::assertNull($this->studio->renders->claim());
        self::assertSame('failed', $this->studio->renders->of(self::ME, $id)['state']);
    }

    public function test_a_video_is_handed_back_only_by_the_run_that_took_it(): void
    {
        $id = $this->studio->renders->ask(self::ME, 'fr', '2027-01-01', 1, []);
        $late = $this->studio->renders->claim()['claim'] ?? '';
        $this->studio->clock->sleep(901);
        $present = $this->studio->renders->claim()['claim'] ?? '';

        foreach ([$late, ''] as $claim) {
            $this->refuses('not-found', fn () => $this->studio->renders->deliver($id, $claim, StudioHarness::film()));
            $this->studio->renders->fail($id, $claim);
        }
        self::assertSame('rendering', $this->studio->renders->of(self::ME, $id)['state']);

        $this->studio->renders->deliver($id, $present, StudioHarness::film());
        self::assertSame('ready', $this->studio->renders->of(self::ME, $id)['state']);
    }

    public function test_a_video_is_its_askers_alone_and_goes_after_a_day(): void
    {
        $id = $this->studio->video();
        $token = (string) $this->studio->renders->of(self::ME, $id)['video_token'];

        $this->refuses('not-found', fn () => $this->studio->renders->of(self::OTHER, $id));
        self::assertTrue($this->studio->renders->isServed($token));
        self::assertFileExists($this->studio->videos->path($token));

        $this->studio->clock->sleep(86_400);
        self::assertFalse($this->studio->renders->isServed($token));
        $this->studio->renders->tidy();
        self::assertFileDoesNotExist($this->studio->videos->path($token));
    }

    public function test_it_keeps_nothing_that_is_not_a_video(): void
    {
        $stream = fopen('data://text/plain,not a video at all', 'rb');
        self::assertNotFalse($stream);

        $this->refuses('bad-video', fn () => $this->studio->videos->keep($stream));
        self::assertSame([], glob($this->studio->directory . '/*'));
    }

    public function test_no_name_leads_out_of_the_directory(): void
    {
        $this->refuses('not-found', fn () => $this->studio->videos->path('../../etc/passwd'));
    }

    private function cards(array $uris): array
    {
        return $this->studio->selection->cards(self::ME, '2027-01-01', 1, PublisherList::FrenchMedia, $uris, false);
    }

    public function test_a_video_cut_short_is_not_kept(): void
    {
        $this->refuses('bad-video', fn () => $this->studio->videos->keep(StudioHarness::film(), 5_000));
        self::assertSame([], glob($this->studio->directory . '/*'));
    }

    public function test_the_words_of_a_video_that_failed_are_not_kept(): void
    {
        $id = $this->studio->renders->ask(self::ME, 'fr', '2027-01-01', 1, [['text' => 'My words']]);
        $this->studio->renders->fail($id, $this->studio->renders->claim()['claim'] ?? '');

        self::assertSame('[]', $this->studio->renders->of(self::ME, $id)['cards']);
    }

    private function refuses(string $reason, \Closure $asked): void
    {
        try {
            $asked();
        } catch (StudioRefusal $refusal) {
            self::assertSame($reason, $refusal->reason);

            return;
        }
        self::fail("nothing was refused as $reason");
    }
}

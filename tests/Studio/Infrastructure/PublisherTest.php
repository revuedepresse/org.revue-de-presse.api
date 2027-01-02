<?php
declare(strict_types=1);

namespace App\Tests\Studio\Infrastructure;

use App\Studio\Domain\Choices;
use App\Studio\Domain\StudioRefusal;
use App\Tests\Studio\StudioHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PublisherTest extends TestCase
{
    private const ME = StudioHarness::ME;
    private const OTHER = StudioHarness::OTHER;
    private const INIT = 'post/publish/video/init';
    private const CREATOR = 'post/publish/creator_info/query';
    private const AGREED = ['description' => "Mes mots 🗞️\n#presse", 'privacyLevel' => 'PUBLIC_TO_EVERYONE', 'allowsComments' => true];

    private StudioHarness $studio;

    protected function setUp(): void
    {
        $this->studio = new StudioHarness();
        $this->studio->connect();
    }

    public function test_it_sends_tiktok_exactly_what_was_agreed(): void
    {
        $id = $this->ask();

        self::assertSame('processing', $this->studio->stateOf($id));
        $sent = $this->sent();
        self::assertSame([
            'title' => "Mes mots 🗞️\n#presse",
            'privacy_level' => 'PUBLIC_TO_EVERYONE',
            'disable_comment' => false,
            'disable_duet' => true,
            'disable_stitch' => true,
            'brand_organic_toggle' => false,
            'brand_content_toggle' => false,
        ], $sent['post_info']);
        self::assertSame('PULL_FROM_URL', $sent['source_info']['source']);
        self::assertMatchesRegularExpression('#\Ahttps://api\.example\.org/api/studio/media/[0-9a-f]{48}\.mp4\z#', $sent['source_info']['video_url']);
    }

    public static function disclosures(): iterable
    {
        yield 'their own brand' => [['ownBrand' => true], true, false];
        yield 'a paid partnership' => [['brandedContent' => true], false, true];
        yield 'both' => [['ownBrand' => true, 'brandedContent' => true], true, true];
    }

    #[DataProvider('disclosures')]
    public function test_it_passes_the_disclosure_on(array $said, bool $organic, bool $branded): void
    {
        $this->ask([...self::AGREED, 'commercial' => true, ...$said]);

        self::assertSame([$organic, $branded], [$this->sent()['post_info']['brand_organic_toggle'], $this->sent()['post_info']['brand_content_toggle']]);
    }

    public function test_a_disclosure_switched_off_says_nothing(): void
    {
        $this->ask([...self::AGREED, 'commercial' => false, 'ownBrand' => true, 'brandedContent' => true]);

        self::assertFalse($this->sent()['post_info']['brand_content_toggle']);
    }

    public static function refusedChoices(): iterable
    {
        yield 'no visibility chosen' => ['choose-privacy', ['privacyLevel' => null]];
        yield 'a visibility TikTok never had' => ['choose-privacy', ['privacyLevel' => 'EVERYONE']];
        yield 'commercial without saying how' => ['disclosure-incomplete', ['commercial' => true]];
        yield 'sponsored and private' => ['branded-private', ['commercial' => true, 'brandedContent' => true, 'privacyLevel' => 'SELF_ONLY']];
        yield 'too long, as TikTok counts' => ['description-too-long', ['description' => str_repeat('🗞', 1_101)]];
    }

    #[DataProvider('refusedChoices')]
    public function test_it_refuses_incomplete_choices(string $reason, array $said): void
    {
        $this->refuses($reason, static fn () => Choices::from([...self::AGREED, ...$said]));
    }

    public static function refusedByAccount(): iterable
    {
        yield 'a visibility it lacks' => ['privacy-unavailable', ['privacy_level_options' => ['SELF_ONLY']]];
        yield 'comments it has off' => ['interaction-unavailable', ['comment_disabled' => true]];
        yield 'videos under a minute' => ['too-long', ['max_video_post_duration_sec' => 59]];
    }

    #[DataProvider('refusedByAccount')]
    public function test_it_refuses_what_the_account_does_not_allow(string $reason, array $creator): void
    {
        $this->studio->answers[self::CREATOR] = self::ok(StudioHarness::creator($creator));

        $this->refuses($reason, $this->ask(...));
        self::assertSame(0, $this->studio->timesAsked(self::INIT));
    }

    public function test_it_says_when_the_account_cannot_post_now(): void
    {
        $this->studio->answers[self::CREATOR] = StudioHarness::json(['error' => ['code' => 'spam_risk_too_many_posts']], 403);

        $this->refuses('cannot-post-now', $this->ask(...));
    }

    public function test_one_video_makes_one_post(): void
    {
        $video = $this->studio->video();
        self::assertSame($video, $this->studio->renders->latestOf(self::ME)['id'] ?? null);
        $this->ask(video: $video);

        self::assertNull($this->studio->renders->latestOf(self::ME));
        $this->refuses('already-published', fn () => $this->ask(video: $video));
        self::assertSame(1, $this->studio->timesAsked(self::INIT));
    }

    public function test_a_refused_post_leaves_its_video_free(): void
    {
        $video = $this->studio->video();
        $this->studio->answers[self::INIT] = StudioHarness::json(['error' => ['code' => 'unaudited_client_can_only_post_to_private_accounts']], 403);
        $id = $this->ask(video: $video);
        self::assertSame(['refused', 'private-account-needed'], [$this->studio->stateOf($id), $this->studio->reasonOf($id)]);

        unset($this->studio->answers[self::INIT]);
        self::assertSame('processing', $this->studio->stateOf($this->ask(video: $video)));
    }

    public function test_nobody_posts_the_video_of_another(): void
    {
        $this->studio->connect(self::OTHER);
        $video = $this->studio->video();

        $this->refuses('not-found', fn () => $this->studio->publisher->ask(self::OTHER, $video, Choices::from(self::AGREED), null, 'UTC'));
    }

    public function test_an_hour_is_from_a_quarter_of_an_hour_to_thirty_days_ahead(): void
    {
        $this->refuses('bad-time', fn () => $this->ask(in: 14 * 60));
        $this->refuses('bad-time', fn () => $this->ask(in: 31 * 86_400));
        self::assertSame('scheduled', $this->studio->stateOf($this->ask(in: 15 * 60)));
        self::assertSame(0, $this->studio->timesAsked(self::INIT));
    }

    public function test_ten_posts_wait_at_most(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->studio->publications->add(self::ME, "render-$i", Choices::from(self::AGREED), $this->now() + 3_600, 'UTC');
        }

        $this->refuses('too-many-scheduled', fn () => $this->ask(in: 3_600));
    }

    public function test_it_goes_out_once_at_its_hour_days_after_the_video_was_made(): void
    {
        $id = $this->ask(in: 29 * 86_400);
        $this->studio->clock->sleep(29 * 86_400 - 1);
        $this->tick();
        self::assertSame('scheduled', $this->studio->stateOf($id));

        $this->studio->clock->sleep(1);
        $publication = $this->studio->publications->of(self::ME, $id);
        $this->studio->publisher->send($publication);
        $this->studio->publisher->send($publication);
        $this->tick();

        self::assertSame(1, $this->studio->timesAsked(self::INIT));
        self::assertSame('published', $this->studio->stateOf($id));
        self::assertSame('7512345678901234567', $this->studio->publications->of(self::ME, $id)['post_id']);
    }

    public function test_it_is_missed_rather_than_late(): void
    {
        $id = $this->ask(in: 3_600);
        $this->studio->clock->sleep(3_600 + 3_601);
        $this->tick();

        self::assertSame('missed', $this->studio->stateOf($id));
        self::assertSame(0, $this->studio->timesAsked(self::INIT));
    }

    public function test_a_cancelled_post_never_goes_out(): void
    {
        $id = $this->ask(in: 3_600);
        $this->refuses('not-found', fn () => $this->studio->publisher->cancel(self::OTHER, $id));
        $this->studio->publisher->cancel(self::ME, $id);
        $this->studio->clock->sleep(3_600);
        $this->tick();

        self::assertSame('cancelled', $this->studio->stateOf($id));
        self::assertSame(0, $this->studio->timesAsked(self::INIT));
    }

    public function test_a_moved_post_waits_for_its_new_hour(): void
    {
        $id = $this->ask(in: 3_600);
        $this->studio->publisher->move(self::ME, $id, $this->now() + 10 * 86_400);
        $this->studio->clock->sleep(3_600);
        $this->tick();
        self::assertSame('scheduled', $this->studio->stateOf($id));

        $this->studio->clock->sleep(10 * 86_400 - 3_600);
        $this->tick();
        self::assertSame('published', $this->studio->stateOf($id));
        $this->refuses('already-started', fn () => $this->studio->publisher->move(self::ME, $id, $this->now() + 3_600));
    }

    public function test_it_does_not_send_when_a_post_was_deleted_or_replaced(): void
    {
        $deleted = $this->ask(in: 3_600);
        $uri = $this->studio->uris(1)[0];
        unset($this->studio->posts[$uri]);
        $this->studio->clock->sleep(3_600);
        $this->tick();
        self::assertSame(['refused', 'post-changed'], [$this->studio->stateOf($deleted), $this->studio->reasonOf($deleted)]);

        $this->studio->write(1);
        $replaced = $this->ask(in: 3_600);
        $this->studio->write(1, cid: 'other');
        $this->studio->clock->sleep(3_600);
        $this->tick();
        self::assertSame('refused', $this->studio->stateOf($replaced));
        self::assertSame(0, $this->studio->timesAsked(self::INIT));
    }

    public function test_it_never_swaps_a_visibility_that_went(): void
    {
        $id = $this->ask(in: 3_600);
        $this->studio->answers[self::CREATOR] = self::ok(StudioHarness::creator(['privacy_level_options' => ['SELF_ONLY']]));
        $this->studio->clock->sleep(3_600);
        $this->tick();

        self::assertSame(['refused', 'privacy-unavailable'], [$this->studio->stateOf($id), $this->studio->reasonOf($id)]);
        self::assertSame(0, $this->studio->timesAsked(self::INIT));
    }

    public function test_it_asks_again_when_tiktok_was_out_of_reach_before_the_sending(): void
    {
        $id = $this->ask(in: 3_600);
        $this->studio->answers[self::CREATOR] = static fn (): MockResponse => new MockResponse('', ['http_code' => 503]);
        $this->studio->clock->sleep(3_600);
        $this->tick();
        self::assertSame('scheduled', $this->studio->stateOf($id));

        unset($this->studio->answers[self::CREATOR]);
        $this->studio->clock->sleep(60);
        $this->tick();
        self::assertSame('published', $this->studio->stateOf($id));
    }

    public function test_an_answer_lost_while_sending_is_never_tried_again(): void
    {
        $this->studio->answers[self::INIT] = static fn (): MockResponse => new MockResponse('', ['error' => 'timed out']);
        $id = $this->ask();
        self::assertSame('uncertain', $this->studio->stateOf($id));

        unset($this->studio->answers[self::INIT]);
        $this->studio->clock->sleep(60);
        $this->tick();
        self::assertSame(1, $this->studio->timesAsked(self::INIT));
    }

    public function test_a_sending_cut_short_is_left_alone(): void
    {
        $id = $this->ask(in: 3_600);
        $this->studio->clock->sleep(3_600);
        self::assertTrue($this->studio->publications->start($id));
        self::assertFalse($this->studio->publications->start($id));

        $this->studio->clock->sleep(601);
        $this->tick();
        self::assertSame('uncertain', $this->studio->stateOf($id));
        self::assertSame(0, $this->studio->timesAsked(self::INIT));
    }

    public function test_it_keeps_the_reason_tiktok_gave(): void
    {
        $id = $this->ask();
        $this->studio->answers['post/publish/status/fetch'] = self::ok(['status' => 'FAILED', 'fail_reason' => 'video_pull_failed']);
        $this->tick();

        self::assertSame(['failed', 'tiktok:video_pull_failed'], [$this->studio->stateOf($id), $this->studio->reasonOf($id)]);
    }

    public function test_it_refreshes_once_and_keeps_the_next_token(): void
    {
        $this->studio->connect(seconds: 60);

        $given = [$this->studio->connections->accessFor(self::ME), $this->studio->connections->accessFor(self::ME)];

        self::assertSame(['access-2', 'access-2'], $given);
        self::assertSame(1, $this->studio->timesAsked('oauth/token'));
        self::assertSame('refresh-2', $this->studio->accounts->tokensOf(self::ME)['refresh'] ?? null);
        self::assertStringNotContainsString('refresh-2', base64_decode((string) $this->studio->db->fetchOne('SELECT tiktok_refresh FROM studio_account WHERE did = ?', [self::ME])));
    }

    public function test_a_connection_needs_every_permission(): void
    {
        $this->studio->answers['oauth/token'] = StudioHarness::json(['open_id' => 'o', 'access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 1, 'scope' => 'user.info.basic']);

        $this->refuses('permission-missing', fn () => $this->studio->connections->connect(self::OTHER, 'code', 'verifier', 'https://x'));
        self::assertNull($this->studio->accounts->tokensOf(self::OTHER));
    }

    public function test_connecting_another_account_cancels_what_waited_for_the_first(): void
    {
        $id = $this->ask(in: 3_600);
        $this->studio->connections->connect(self::ME, 'code', 'verifier', 'https://x');

        self::assertSame('cancelled', $this->studio->stateOf($id));
    }

    public function test_disconnecting_leaves_nothing(): void
    {
        $id = $this->ask(in: 3_600);
        $this->studio->connections->disconnect(self::ME);

        self::assertSame(1, $this->studio->timesAsked('oauth/revoke'));
        $this->assertNothingLeft($id);
    }

    public function test_a_permission_withdrawn_at_tiktok_leaves_nothing_either(): void
    {
        $id = $this->ask(in: 3_600);
        $this->studio->connections->withdrawn('open-' . self::ME);

        $this->assertNothingLeft($id);
    }

    public function test_an_account_with_a_post_waiting_is_not_idle(): void
    {
        $this->ask(in: 3_600);

        self::assertSame([], $this->studio->accounts->idleSince($this->now() + 1));
        $this->studio->publications->cancelAllOf(self::ME);
        self::assertSame([self::ME], $this->studio->accounts->idleSince($this->now() + 1));
    }

    private function assertNothingLeft(string $id): void
    {
        self::assertNull($this->studio->accounts->tokensOf(self::ME));
        self::assertSame('cancelled', $this->studio->stateOf($id));
        self::assertSame([], glob($this->studio->directory . '/*'));
    }

    private function ask(array $choices = self::AGREED, ?int $in = null, ?string $video = null): string
    {
        return $this->studio->publisher->ask(
            self::ME,
            $video ?? $this->studio->video(),
            Choices::from($choices),
            $in === null ? null : $this->now() + $in,
            'Europe/Paris',
        );
    }

    public function test_it_forgets_who_has_not_come_back_but_not_who_is_barred(): void
    {
        $accounts = $this->studio->accounts;
        $this->studio->db->update('studio_account', ['barred' => 1], ['did' => self::OTHER]);
        $this->studio->clock->sleep(90 * 86_400 + 1);
        $accounts->forgetIdle();
        self::assertSame('me.example', $accounts->handleOf(self::ME), 'a connected account stays');

        $this->studio->connections->disconnect(self::ME);
        $accounts->forgetIdle();
        self::assertSame('', $accounts->handleOf(self::ME));
        self::assertTrue($accounts->isBarred(self::OTHER));
    }

    private function tick(): void
    {
        $this->studio->publisher->sendDue();
        $this->studio->publisher->followAll();
        $this->studio->renders->tidy();
    }

    private function now(): int
    {
        return $this->studio->clock->now()->getTimestamp();
    }

    private function sent(): array
    {
        return array_values(array_filter($this->studio->asked, static fn (array $call): bool => $call['path'] === self::INIT))[0]['body'];
    }

    private static function ok(array $data): \Closure
    {
        return static fn (): MockResponse => StudioHarness::json(['data' => $data, 'error' => ['code' => 'ok']]);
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

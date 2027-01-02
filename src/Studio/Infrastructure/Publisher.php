<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure;

use App\Studio\Domain\Choices;
use App\Studio\Domain\StudioRefusal;
use App\Studio\Infrastructure\Database\Accounts;
use App\Studio\Infrastructure\Database\Publications;
use App\Studio\Infrastructure\Database\Renders;
use App\Studio\Infrastructure\Media\Videos;
use App\Studio\Infrastructure\TikTok\Connections;
use App\Studio\Infrastructure\TikTok\TikTok;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class Publisher
{
    private const SPARE_SECONDS = 3 * 3_600;

    public function __construct(
        private readonly Accounts $accounts,
        private readonly Publications $publications,
        private readonly Renders $renders,
        private readonly Videos $videos,
        private readonly Selection $selection,
        private readonly Connections $connections,
        private readonly TikTok $tiktok,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $openId the TikTok account the person was shown
     * @return string the id of the post, sent already unless it has an hour
     */
    public function ask(string $did, string $renderId, string $openId, Choices $choices, ?int $at, string $zone): string
    {
        $render = $this->renders->of($did, $renderId);
        if ($render['state'] !== 'ready' || (int) $render['ends_at'] <= $this->clock->now()->getTimestamp()) {
            throw new StudioRefusal('video-expired', 410);
        }
        $choices->assertHoldFor($this->connections->with($did, $this->tiktok->creator(...), $openId));

        $id = $this->publications->add($did, $renderId, $openId, $choices, $at, $zone);
        $this->renders->keepUntil($renderId, ($at ?? $this->clock->now()->getTimestamp()) + self::SPARE_SECONDS);
        if ($at === null) {
            $this->send($this->publications->of($did, $id));
        }

        return $id;
    }

    public function move(string $did, string $id, int $at): void
    {
        $this->publications->move($did, $id, $at);
        $this->renders->keepUntil((string) $this->publications->of($did, $id)['render_id'], $at + self::SPARE_SECONDS);
    }

    public function cancel(string $did, string $id): void
    {
        $this->publications->cancel($did, $id);
        $this->renders->giveBack((string) $this->publications->of($did, $id)['render_id']);
    }

    /** @param array<string, mixed> $publication */
    public function send(array $publication): void
    {
        $id = (string) $publication['id'];
        $did = (string) $publication['did'];

        try {
            if ($this->accounts->isBarred($did)) {
                throw new StudioRefusal('barred', 403);
            }
            $choices = Choices::from(json_decode((string) $publication['choices'], true, 8, JSON_THROW_ON_ERROR));
            $render = $this->renders->of($did, (string) $publication['render_id']);
            if ($render['state'] !== 'ready') {
                throw new StudioRefusal('video-expired', 410);
            }
            if (!$this->selection->stillHolds($did, json_decode((string) $render['cards'], true, 32, JSON_THROW_ON_ERROR))) {
                throw new StudioRefusal('post-changed', 409);
            }
            [$access, $creator] = $this->connections->with(
                $did,
                fn (string $access): array => [$access, $this->tiktok->creator($access)],
                (string) $publication['tiktok_open_id'],
            );
            $choices->assertHoldFor($creator);
        } catch (StudioRefusal $refusal) {
            // Out of reach for a moment: the next round asks again, until the hour is missed.
            if (!$refusal->isPassing() || (int) $publication['immediate'] === 1) {
                $this->publications->settle($id, 'scheduled', 'refused', $refusal->reason);
            }

            return;
        }

        if (!$this->publications->start($id)) {
            return;
        }

        try {
            $this->publications->accepted($id, $this->tiktok->post($access, $choices->asPostInfo(), $this->videos->url((string) $render['video_token'])));
        } catch (StudioRefusal $refusal) {
            $this->logger->warning('studio post not accepted', ['publication' => $id, 'reason' => $refusal->reason]);
            if ($refusal->reason === 'tiktok-busy') {
                // Turned away, so not taken: it may be asked again.
                $this->publications->settle($id, 'sending', (int) $publication['immediate'] === 1 ? 'refused' : 'scheduled', $refusal->reason);

                return;
            }
            $this->publications->settle($id, 'sending', $refusal->isPassing() ? 'uncertain' : 'refused', $refusal->reason);
        }
    }

    /** @param array<string, mixed> $publication */
    public function follow(array $publication): void
    {
        $did = (string) $publication['did'];
        try {
            $said = $this->connections->with(
                $did,
                fn (string $access): array => $this->tiktok->status($access, (string) $publication['publish_id']),
                (string) $publication['tiktok_open_id'],
            );
        } catch (StudioRefusal $refusal) {
            if (!$refusal->isPassing()) {
                $this->publications->settle((string) $publication['id'], 'processing', 'uncertain', $refusal->reason);
            }

            return;
        }

        $to = match ($said['status']) {
            'PUBLISH_COMPLETE' => 'published',
            'FAILED' => 'failed',
            default => null,
        };
        if ($to === null) {
            $this->renders->keepUntil((string) $publication['render_id'], $this->clock->now()->getTimestamp() + 3_600);

            return;
        }
        $reason = $said['reason'] === null ? null : 'tiktok:' . substr((string) preg_replace('/[^a-z0-9_]/', '', $said['reason']), 0, 80);
        if ($this->publications->settle((string) $publication['id'], 'processing', $to, $reason, $said['postId']) && $to === 'published') {
            $this->renders->letGo((string) $publication['render_id']);
        }
    }

    public function sendDue(): void
    {
        foreach ($this->publications->miss() as $missed) {
            $this->renders->giveBack((string) $missed['render_id']);
        }
        $this->publications->giveUpOnLost();
        foreach ($this->publications->due() as $publication) {
            $this->send($publication);
        }
    }

    public function followAll(): void
    {
        foreach ($this->publications->inProgress() as $publication) {
            $this->follow($publication);
        }
    }
}

<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\TikTok;

use App\Studio\Domain\StudioRefusal;
use App\Studio\Infrastructure\Database\Accounts;
use App\Studio\Infrastructure\Database\Publications;
use App\Studio\Infrastructure\Database\Renders;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The TikTok account each Bluesky account has connected.
 */
final class Connections
{
    private const LEAD_SECONDS = 120;

    public function __construct(
        private readonly Accounts $accounts,
        private readonly Publications $publications,
        private readonly Renders $renders,
        private readonly TikTok $tiktok,
        private readonly LockFactory $locks,
        private readonly ClockInterface $clock,
    ) {
    }

    public function connect(string $did, string $code, string $verifier, string $redirectUri): void
    {
        $tokens = $this->tiktok->exchange($code, $verifier, $redirectUri);
        if (array_diff(TikTok::SCOPES, $tokens['scopes']) !== []) {
            throw new StudioRefusal('permission-missing', 409);
        }
        $held = $this->accounts->tokensOf($did);
        if ($held !== null && $held['openId'] !== $tokens['openId']) {
            $this->publications->cancelAllOf($did);
        }
        $this->keep($did, $tokens);
    }

    /** A usable access token; refreshed once however many ask at the same time. */
    public function accessFor(string $did): string
    {
        $lock = $this->locks->createLock('studio-tiktok-' . $did, 60);
        $lock->acquire(true);
        try {
            $held = $this->accounts->tokensOf($did) ?? throw new StudioRefusal('tiktok-disconnected', 409);
            if ($held['accessEndsAt'] - self::LEAD_SECONDS > $this->clock->now()->getTimestamp()) {
                return $held['access'];
            }
            try {
                $tokens = $this->tiktok->refresh($held['refresh']);
            } catch (StudioRefusal $refusal) {
                if ($refusal->reason === 'tiktok-disconnected') {
                    $this->accounts->dropTokens($did);
                }
                throw $refusal;
            }
            $this->keep($did, $tokens);

            return $tokens['access'];
        } finally {
            $lock->release();
        }
    }

    public function disconnect(string $did): void
    {
        $this->publications->cancelAllOf($did);
        try {
            $this->tiktok->revoke($this->accessFor($did));
        } catch (StudioRefusal) {
            // Already gone there, or out of reach: nothing stays here either way.
        }
        $this->forget($did);
    }

    /** TikTok says the person withdrew the permission from their side. */
    public function withdrawn(string $openId): void
    {
        foreach ($this->accounts->heldBy($openId) as $did) {
            $this->publications->cancelAllOf($did);
            $this->forget($did);
        }
    }

    private function forget(string $did): void
    {
        $this->accounts->dropTokens($did);
        $this->renders->dropAllOf($did);
    }

    /** @param array{openId: string, access: string, refresh: string, seconds: int} $tokens */
    private function keep(string $did, array $tokens): void
    {
        $this->accounts->keepTokens(
            $did,
            $tokens['openId'],
            $tokens['access'],
            $tokens['refresh'],
            $this->clock->now()->getTimestamp() + $tokens['seconds'],
        );
    }
}

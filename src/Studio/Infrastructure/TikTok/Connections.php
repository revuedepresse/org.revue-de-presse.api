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
        $this->alone($did, function () use ($did, $tokens): void {
            $this->publications->cancelThoseForAnotherThan($did, $tokens['openId']);
            $this->keep($did, $tokens);
            $this->accounts->noteConnected($did);
        });
    }

    /**
     * Asks TikTok something with a usable token, and once more with a new one
     * when TikTok no longer takes the one held.
     *
     * @template T
     * @param \Closure(string $access, string $openId): T $ask
     * @param string|null $openId the TikTok account it has to be, when that was agreed
     * @return T
     */
    public function with(string $did, \Closure $ask, ?string $openId = null): mixed
    {
        $held = $this->held($did, $openId);
        try {
            return $ask($held['access'], $held['openId']);
        } catch (StudioRefusal $refusal) {
            if ($refusal->reason !== 'tiktok-disconnected') {
                throw $refusal;
            }
        }

        $renewed = $this->held($did, $openId, $held['access']);
        try {
            return $ask($renewed['access'], $renewed['openId']);
        } catch (StudioRefusal $refusal) {
            if ($refusal->reason === 'tiktok-disconnected') {
                $this->alone($did, function () use ($did, $renewed): void {
                    if (($this->accounts->tokensOf($did)['access'] ?? null) === $renewed['access']) {
                        $this->accounts->dropTokens($did);
                    }
                });
            }
            throw $refusal;
        }
    }

    /** @return bool whether TikTok confirmed the withdrawal; nothing stays here either way */
    public function disconnect(string $did): bool
    {
        $this->publications->cancelAllOf($did);
        try {
            $this->tiktok->revoke($this->held($did)['access']);
            $isConfirmed = true;
        } catch (StudioRefusal $refusal) {
            $isConfirmed = $refusal->reason === 'tiktok-disconnected';
        }
        $this->alone($did, fn () => $this->forget($did));

        return $isConfirmed;
    }

    /** TikTok says the person withdrew, at that moment, the permission from their side. */
    public function withdrawn(string $openId, int $at): void
    {
        foreach ($this->accounts->heldBy($openId, $at) as $did) {
            $this->publications->cancelAllOf($did);
            $this->alone($did, fn () => $this->forget($did));
        }
    }

    /**
     * The tokens, renewed once however many ask at the same time.
     *
     * @param string|null $refused an access token TikTok turned down before its end
     * @return array{openId: string, access: string}
     */
    private function held(string $did, ?string $openId = null, ?string $refused = null): array
    {
        return $this->alone($did, function () use ($did, $openId, $refused): array {
            $held = $this->accounts->tokensOf($did) ?? throw new StudioRefusal('tiktok-disconnected', 409);
            if ($openId !== null && $held['openId'] !== $openId) {
                throw new StudioRefusal('account-changed', 409);
            }
            if ($held['access'] !== $refused && $held['accessEndsAt'] - self::LEAD_SECONDS > $this->clock->now()->getTimestamp()) {
                return $held;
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

            return $tokens;
        });
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function alone(string $did, \Closure $work): mixed
    {
        $lock = $this->locks->createLock('studio-tiktok-' . $did, 60);
        $lock->acquire(true);
        try {
            return $work();
        } finally {
            $lock->release();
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

<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\TikTok;

use App\Studio\Domain\StudioRefusal;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The few calls the studio makes to TikTok.
 *
 * A refusal it names keeps TikTok's own code after `tiktok:`; an answer that
 * never came is `tiktok-unavailable`, and a call it turned away for now is
 * `tiktok-busy`.
 */
final class TikTok
{
    public const SCOPES = ['user.info.basic', 'video.publish'];
    private const HOST = 'https://open.tiktokapis.com/v2/';
    private const CANNOT_POST_NOW = ['spam_risk_too_many_posts', 'spam_risk_user_banned_from_posting', 'reached_active_user_cap'];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $clientKey,
        private readonly string $clientSecret,
    ) {
    }

    /** @return array{openId: string, access: string, refresh: string, seconds: int, scopes: list<string>} */
    public function exchange(string $code, string $verifier, string $redirectUri): array
    {
        return $this->tokens([
            'grant_type' => 'authorization_code', 'code' => $code,
            'code_verifier' => $verifier, 'redirect_uri' => $redirectUri,
        ]);
    }

    /** @return array{openId: string, access: string, refresh: string, seconds: int, scopes: list<string>} */
    public function refresh(string $refresh): array
    {
        return $this->tokens(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
    }

    public function revoke(string $access): void
    {
        if (is_string($this->form('oauth/revoke/', ['token' => $access])['error'] ?? null)) {
            throw new StudioRefusal('tiktok-unavailable', 502);
        }
    }

    /** @return array{nickname: string, username: ?string, avatar: ?string, privacyLevels: list<string>, commentsOff: bool, duetsOff: bool, stitchesOff: bool, mostSeconds: int} */
    public function creator(string $access): array
    {
        $data = $this->call('post/publish/creator_info/query/', $access, null);
        if (!is_string($data['creator_nickname'] ?? null)) {
            throw new StudioRefusal('tiktok-unavailable', 502);
        }

        return [
            'nickname' => $data['creator_nickname'],
            'username' => $data['creator_username'] ?? null,
            'avatar' => $data['creator_avatar_url'] ?? null,
            'privacyLevels' => array_values(array_filter((array) ($data['privacy_level_options'] ?? []), is_string(...))),
            'commentsOff' => ($data['comment_disabled'] ?? false) === true,
            'duetsOff' => ($data['duet_disabled'] ?? false) === true,
            'stitchesOff' => ($data['stitch_disabled'] ?? false) === true,
            'mostSeconds' => (int) ($data['max_video_post_duration_sec'] ?? 0),
        ];
    }

    /** @param array<string, mixed> $postInfo */
    public function post(string $access, array $postInfo, string $videoUrl): string
    {
        $data = $this->call('post/publish/video/init/', $access, [
            'post_info' => $postInfo,
            'source_info' => ['source' => 'PULL_FROM_URL', 'video_url' => $videoUrl],
        ]);

        return is_string($data['publish_id'] ?? null) ? $data['publish_id'] : throw new StudioRefusal('tiktok-unavailable', 502);
    }

    /** @return array{status: string, reason: ?string, postId: ?string} */
    public function status(string $access, string $publishId): array
    {
        $data = $this->call('post/publish/status/fetch/', $access, ['publish_id' => $publishId]);
        $posts = (array) ($data['publicaly_available_post_id'] ?? []);

        return [
            'status' => (string) ($data['status'] ?? ''),
            'reason' => is_string($data['fail_reason'] ?? null) ? $data['fail_reason'] : null,
            'postId' => $posts === [] ? null : (string) reset($posts),
        ];
    }

    /** @return array{openId: string, access: string, refresh: string, seconds: int, scopes: list<string>} */
    private function tokens(array $form): array
    {
        $said = $this->form('oauth/token/', $form);
        foreach (['open_id', 'access_token', 'refresh_token'] as $name) {
            if (!is_string($said[$name] ?? null) || $said[$name] === '') {
                throw ($said['error'] ?? null) === 'invalid_grant'
                    ? new StudioRefusal('tiktok-disconnected', 409)
                    : new StudioRefusal('tiktok-unavailable', 502);
            }
        }

        return [
            'openId' => $said['open_id'],
            'access' => $said['access_token'],
            'refresh' => $said['refresh_token'],
            'seconds' => max(0, (int) ($said['expires_in'] ?? 0)),
            'scopes' => array_map(trim(...), explode(',', (string) ($said['scope'] ?? ''))),
        ];
    }

    /** @return array<mixed> */
    private function form(string $path, array $form): array
    {
        return $this->send($path, [
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            'body' => ['client_key' => $this->clientKey, 'client_secret' => $this->clientSecret, ...$form],
        ])[1];
    }

    /** @return array<mixed> */
    private function call(string $path, string $access, ?array $body): array
    {
        [$status, $said] = $this->send($path, [
            'headers' => ['Authorization' => 'Bearer ' . $access, 'Content-Type' => 'application/json; charset=UTF-8'],
            ...($body === null ? [] : ['body' => json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]),
        ]);

        $code = $said['error']['code'] ?? null;
        if (is_string($code) && $code !== 'ok') {
            throw match (true) {
                in_array($code, ['access_token_invalid', 'scope_not_authorized'], true) => new StudioRefusal('tiktok-disconnected', 409),
                in_array($code, self::CANNOT_POST_NOW, true) => new StudioRefusal('cannot-post-now', 409),
                $code === 'unaudited_client_can_only_post_to_private_accounts' => new StudioRefusal('private-account-needed', 409),
                $code === 'rate_limit_exceeded' => new StudioRefusal('tiktok-busy', 503),
                $code === 'internal_error' => new StudioRefusal('tiktok-unavailable', 503),
                default => new StudioRefusal('tiktok:' . substr((string) preg_replace('/[^a-z0-9_]/', '', $code), 0, 80), 409),
            };
        }
        if ($status >= 300 || !is_array($said['data'] ?? null)) {
            throw new StudioRefusal('tiktok-unavailable', 502);
        }

        return $said['data'];
    }

    /** @return array{int, array<mixed>} */
    private function send(string $path, array $options): array
    {
        if ($this->clientKey === '' || $this->clientSecret === '') {
            throw new StudioRefusal('tiktok-unavailable', 503);
        }
        try {
            $response = $this->http->request('POST', self::HOST . $path, ['timeout' => 10, 'max_duration' => 20, ...$options]);
            $status = $response->getStatusCode();
            $said = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface $exception) {
            throw new StudioRefusal('tiktok-unavailable', 502, $exception);
        }
        if ($status >= 500) {
            throw new StudioRefusal('tiktok-unavailable', 502);
        }

        return [$status, is_array($said) ? $said : []];
    }
}

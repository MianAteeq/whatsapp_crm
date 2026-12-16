<?php

namespace App\Services\Social;

use App\Models\TikTokConnection;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TikTokOAuth
{
    public const CALLBACK = '/api/v1/social/tiktok/callback';
    public const SCOPE_REJECTED = 1002;
    private const INVALID_GRANT = 1001;
    private const API = 'https://open.tiktokapis.com/v2';
    private const SCOPE = 'user.info.basic';

    public function requestedScopes(): array
    {
        $scopes = [self::SCOPE];
        foreach (['sandbox_direct_post' => 'video.publish', 'sandbox_draft_upload' => 'video.upload'] as $flag => $scope) {
            if (config('services.tiktok.sandbox') && config("services.tiktok.$flag")) {
                $scopes[] = $scope;
            }
        }

        return $scopes;
    }

    public function postingApp(): string
    {
        return hash('sha256', (config('services.tiktok.sandbox') ? 'sandbox:' : 'production:') . config('services.tiktok.client_key'));
    }

    public function enabled(): bool
    {
        $url = config('services.tiktok.redirect_uri');

        return config('services.tiktok.enabled')
            && filled(config('services.tiktok.client_key'))
            && filled(config('services.tiktok.client_secret'))
            && is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL)
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_PATH) === self::CALLBACK
            && !strpbrk($url, '?#');
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://www.tiktok.com/v2/auth/authorize/?' . http_build_query([
            'client_key' => config('services.tiktok.client_key'),
            'redirect_uri' => config('services.tiktok.redirect_uri'),
            'response_type' => 'code',
            'scope' => implode(',', $this->requestedScopes()),
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(int $tenant, #[\SensitiveParameter] string $code, ?int $connectionId = null): void
    {
        [$openId, $credentials] = $this->exchange([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => config('services.tiktok.redirect_uri'),
        ]);
        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
            ->withToken($credentials['access_token'])
            ->get(self::API . '/user/info/', ['fields' => 'open_id,display_name']);
        $profile = $response->json('data.user');
        if (!$response->successful() || $response->json('error.code') !== 'ok'
            || !is_array($profile) || ($profile['open_id'] ?? null) !== $openId) {
            throw new RuntimeException('TikTok identity lookup failed.', $response->status());
        }

        $identity = ['tenant_id' => $tenant, 'account_id' => $openId];
        $displayName = $profile['display_name'] ?? '';
        $attributes = $credentials + ['posting_app' => $this->postingApp(), 'name' => is_string($displayName) && $displayName !== ''
            ? mb_substr($displayName, 0, 255) : 'TikTok account'];
        if ($connectionId !== null) {
            TikTokConnection::where($identity)->findOrFail($connectionId)->update($attributes);
        } else {
            TikTokConnection::updateOrCreate($identity, $attributes);
        }
    }

    public function refresh(TikTokConnection $connection): bool
    {
        if (!$connection->refresh_token || !$this->enabled()
            || ($connection->posting_app && $connection->posting_app !== $this->postingApp())) {
            return false;
        }

        $current = TikTokConnection::whereKey($connection->id)
            ->where('access_token', $connection->getRawOriginal('access_token'));
        try {
            [$openId, $credentials] = $this->exchange([
                'grant_type' => 'refresh_token',
                'refresh_token' => $connection->refresh_token,
            ]);
            if ($openId !== $connection->account_id) {
                throw new RuntimeException('TikTok account has changed.', self::INVALID_GRANT);
            }
        } catch (RuntimeException $error) {
            if ($error->getCode() !== self::INVALID_GRANT) {
                throw $error;
            }
            $current->update(['access_token' => null, 'refresh_token' => null, 'expires_at' => null, 'granted_scopes' => null, 'status' => 'reconnect_required']);
            $connection->refresh();
            return false;
        }

        $connection->fill($credentials);
        $current->update($connection->getDirty());
        $connection->refresh();

        return true;
    }

    public function verify(TikTokConnection $connection): array
    {
        if (!$this->enabled()) {
            return [
                'verified' => false,
                'status' => 'pending_app_approval',
                'message' => 'TikTok Login Kit is not configured.',
            ];
        }

        if (!$connection->access_token) {
            if ($connection->status !== 'reconnect_required') {
                $connection->update(['status' => 'reconnect_required']);
            }
            return [
                'verified' => false,
                'status' => 'reconnect_required',
                'message' => 'Access token is missing. Reconnect your TikTok account.',
            ];
        }

        if ($connection->expires_at && $connection->expires_at->isPast()) {
            if (!$connection->refresh_token) {
                $connection->update(['status' => 'token_expired']);
                return [
                    'verified' => false,
                    'status' => 'token_expired',
                    'message' => 'TikTok access token expired and no refresh token is available.',
                ];
            }
            try {
                $refreshed = $this->refresh($connection);
                if (!$refreshed) {
                    return [
                        'verified' => false,
                        'status' => 'reconnect_required',
                        'message' => 'TikTok authorization expired or was revoked. Reconnect your account.',
                    ];
                }
            } catch (RuntimeException $error) {
                return [
                    'verified' => false,
                    'status' => 'api_request_failed',
                    'message' => 'Could not refresh TikTok access token. Try again shortly.',
                ];
            }
        }

        $response = $this->fetchUserInfo($connection->access_token);
        if (($response['status'] ?? 0) === 401 || ($response['error_code'] ?? null) === 'access_token_invalid') {
            if ($connection->refresh_token) {
                try {
                    if ($this->refresh($connection)) {
                        $response = $this->fetchUserInfo($connection->access_token);
                    } else {
                        return [
                            'verified' => false,
                            'status' => 'reconnect_required',
                            'message' => 'TikTok access token was revoked. Reconnect your account.',
                        ];
                    }
                } catch (RuntimeException) {
                    return [
                        'verified' => false,
                        'status' => 'api_request_failed',
                        'message' => 'Could not refresh TikTok access token. Try again shortly.',
                    ];
                }
            } else {
                $connection->update(['status' => 'token_expired']);
                return [
                    'verified' => false,
                    'status' => 'token_expired',
                    'message' => 'TikTok access token expired. Reconnect your account.',
                ];
            }
        }

        if (!($response['ok'] ?? false)) {
            $errorCode = $response['error_code'] ?? null;
            if ($errorCode === 'scope_not_authorized') {
                return [
                    'verified' => true,
                    'status' => 'connected',
                    'message' => 'Connected, but basic profile scope is restricted or requires re-authorization.',
                ];
            }

            return [
                'verified' => false,
                'status' => 'api_request_failed',
                'message' => 'TikTok user info request failed (HTTP ' . ($response['status'] ?? 502) . ').',
            ];
        }

        $profile = $response['user'] ?? [];
        if (($profile['open_id'] ?? null) !== $connection->account_id) {
            $connection->update(['status' => 'reconnect_required']);
            return [
                'verified' => false,
                'status' => 'reconnect_required',
                'message' => 'Authorized TikTok account does not match stored account.',
            ];
        }

        $displayName = $profile['display_name'] ?? '';
        $updates = ['status' => 'connected'];
        if (is_string($displayName) && $displayName !== '') {
            $updates['name'] = mb_substr($displayName, 0, 255);
        }
        $connection->update($updates);

        return [
            'verified' => true,
            'status' => 'connected',
            'message' => 'TikTok account verified and active.',
        ];
    }

    private function fetchUserInfo(#[\SensitiveParameter] string $accessToken): array
    {
        try {
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
                ->withToken($accessToken)
                ->get(self::API . '/user/info/', ['fields' => 'open_id,display_name']);
        } catch (\Throwable) {
            return ['ok' => false, 'status' => 503, 'error_code' => 'network_error'];
        }

        $errorCode = $response->json('error.code');
        $user = $response->json('data.user');

        return [
            'ok' => $response->successful() && $errorCode === 'ok' && is_array($user),
            'status' => $response->status(),
            'error_code' => $errorCode,
            'user' => is_array($user) ? $user : null,
        ];
    }

    public function revoke(#[\SensitiveParameter] string $accessToken): bool
    {
        if (!filled(config('services.tiktok.client_key')) || !filled(config('services.tiktok.client_secret'))) {
            return false;
        }

        $response = $this->oauthRequest('revoke', ['token' => $accessToken]);

        return $response->successful() && !$response->json('error');
    }

    private function exchange(#[\SensitiveParameter] array $grant): array
    {
        $response = $this->oauthRequest('token', $grant);
        if (!$response->successful() || $response->json('error')) {
            $status = match ($response->json('error')) {
                'invalid_grant' => self::INVALID_GRANT,
                'invalid_scope', 'scope_not_authorized' => self::SCOPE_REJECTED,
                default => $response->status(),
            };
            throw new RuntimeException('TikTok token request failed.', $status);
        }

        $openId = $response->json('open_id');
        $access = $response->json('access_token');
        $refresh = $response->json('refresh_token');
        $scope = $response->json('scope');
        $grantedScopes = is_string($scope)
            ? array_values(array_unique(array_map('trim', explode(',', $scope))))
            : [];
        $expiry = filter_var($response->json('expires_in'), FILTER_VALIDATE_INT);
        if (!is_string($openId) || $openId === '' || strlen($openId) > 255
            || !is_string($access) || $access === '' || !is_string($refresh) || $refresh === ''
            || !in_array(self::SCOPE, $grantedScopes, true)
            || array_diff($grantedScopes, $this->requestedScopes()) || $expiry < 1) {
            throw new RuntimeException('TikTok returned incomplete authorization.', self::INVALID_GRANT);
        }

        return [$openId, [
            'access_token' => $access,
            'refresh_token' => $refresh,
            'expires_at' => now()->addSeconds($expiry),
            'granted_scopes' => $grantedScopes,
            'status' => 'connected',
        ]];
    }

    private function oauthRequest(string $endpoint, #[\SensitiveParameter] array $parameters)
    {
        return Http::asForm()->acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
            ->post(self::API . '/oauth/' . $endpoint . '/', $parameters + [
                'client_key' => config('services.tiktok.client_key'),
                'client_secret' => config('services.tiktok.client_secret'),
            ]);
    }
}

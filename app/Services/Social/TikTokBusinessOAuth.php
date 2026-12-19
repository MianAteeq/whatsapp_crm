<?php

namespace App\Services\Social;

use App\Models\TikTokBusinessConnection;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TikTokBusinessOAuth
{
    public const ADVERTISER_CALLBACK = '/api/v1/social/tiktok-business/advertiser/callback';
    public const MESSAGING_CALLBACK = '/api/v1/social/tiktok-business/messaging/callback';
    public const ACCOUNTS_CALLBACK = '/api/v1/social/tiktok-business/accounts/callback';
    private const BUSINESS_API = 'https://business-api.tiktok.com/open_api/v1.3';
    private const TIKTOK_API = 'https://open.tiktokapis.com/v2';

    public function appConfigured(): bool
    {
        return (bool) config('services.tiktok_business.enabled')
            && filled(config('services.tiktok_business.app_id'))
            && filled(config('services.tiktok_business.app_secret'));
    }

    public function advertiserEnabled(): bool
    {
        $url = config('services.tiktok_business.advertiser_redirect_uri');

        return $this->appConfigured() && $this->validRedirect($url, self::ADVERTISER_CALLBACK);
    }

    public function messagingEnabled(): bool
    {
        $url = config('services.tiktok_business.messaging_redirect_uri');

        return $this->appConfigured() && $this->validRedirect($url, self::MESSAGING_CALLBACK);
    }

    public function accountsEnabled(): bool
    {
        $url = config('services.tiktok_business.accounts_redirect_uri');

        return $this->appConfigured() && $this->validRedirect($url, self::ACCOUNTS_CALLBACK);
    }

    public function advertiserAuthorizationUrl(string $state): string
    {
        return 'https://business-api.tiktok.com/portal/auth?' . http_build_query([
            'app_id' => config('services.tiktok_business.app_id'),
            'state' => $state,
            'redirect_uri' => config('services.tiktok_business.advertiser_redirect_uri'),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function messagingAuthorizationUrl(string $state): string
    {
        return 'https://www.tiktok.com/v2/auth/authorize/?' . http_build_query([
            'client_key' => config('services.tiktok_business.app_id'),
            'redirect_uri' => config('services.tiktok_business.messaging_redirect_uri'),
            'response_type' => 'code',
            'scope' => 'user.info.basic,im.message.read,im.message.send',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function accountsAuthorizationUrl(string $state): string
    {
        $scopes = trim((string) config('services.tiktok_business.accounts_scopes', 'user.info.basic,user.info.profile,user.info.stats,video.list,comment.list,comment.list.manage,video.publish'));

        return 'https://www.tiktok.com/v2/auth/authorize/?' . http_build_query([
            'client_key' => config('services.tiktok_business.app_id'),
            'redirect_uri' => config('services.tiktok_business.accounts_redirect_uri'),
            'response_type' => 'code',
            'scope' => $scopes,
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connectAdvertiser(int $tenantId, #[\SensitiveParameter] string $authCode, ?int $connectionId = null): TikTokBusinessConnection
    {
        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
            ->post(self::BUSINESS_API . '/oauth2/access_token/', [
                'app_id' => config('services.tiktok_business.app_id'),
                'secret' => config('services.tiktok_business.app_secret'),
                'auth_code' => $authCode,
            ]);

        $code = $response->json('code');
        $data = $response->json('data');
        if (!$response->successful() || $code !== 0 || !is_array($data) || empty($data['access_token'])) {
            throw new RuntimeException($response->json('message') ?: 'TikTok Business advertiser token exchange failed.', $response->status() ?: 422);
        }

        $accessToken = (string) $data['access_token'];
        $advertiserIds = array_values(array_map('strval', (array) ($data['advertiser_ids'] ?? [])));
        $scopes = array_values(array_map('strval', (array) ($data['scope'] ?? [])));

        $advertisers = $this->fetchAdvertisers($accessToken);
        if (!empty($advertisers)) {
            $advertiserIds = array_values(array_unique(array_merge(
                $advertiserIds,
                array_filter(array_map(fn ($a) => isset($a['advertiser_id']) ? (string) $a['advertiser_id'] : null, $advertisers))
            )));
        }

        $primaryId = $advertiserIds[0] ?? 'advertiser_grant';
        $primaryName = $advertisers[0]['advertiser_name'] ?? ('Advertiser ' . $primaryId);

        $attributes = [
            'name' => mb_substr((string) $primaryName, 0, 255),
            'access_token' => $accessToken,
            'advertiser_ids' => $advertiserIds,
            'granted_scopes' => $scopes,
            'status' => empty($advertiserIds) ? 'advertiser_authorization_required' : 'connected',
            'metadata' => ['advertisers' => $advertisers],
            'last_verified_at' => now(),
        ];

        if ($connectionId !== null) {
            $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
                ->where('connection_type', 'advertiser')
                ->findOrFail($connectionId);
            $connection->update($attributes);
            return $connection->fresh();
        }

        return TikTokBusinessConnection::updateOrCreate(
            ['tenant_id' => $tenantId, 'connection_type' => 'advertiser', 'account_id' => $primaryId],
            $attributes
        );
    }

    public function connectMessagingAccount(int $tenantId, #[\SensitiveParameter] string $code, ?int $connectionId = null): TikTokBusinessConnection
    {
        $response = Http::asJson()->acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
            ->post(self::BUSINESS_API . '/tt_user/oauth2/token/', [
                'client_id' => config('services.tiktok_business.app_id'),
                'client_secret' => config('services.tiktok_business.app_secret'),
                'auth_code' => $code,
                'grant_type' => 'authorization_code',
                'redirect_uri' => config('services.tiktok_business.messaging_redirect_uri'),
            ]);

        $payload = $response->json('data') ?? $response->json();
        $apiCode = $response->json('code');
        if (!$response->successful() || ($apiCode !== null && $apiCode !== 0) || empty($payload['access_token']) || empty($payload['open_id'])) {
            throw new RuntimeException($response->json('message') ?: 'TikTok Business account-holder token exchange failed.', $response->status() ?: 422);
        }

        $openId = (string) $payload['open_id'];
        $accessToken = (string) $payload['access_token'];
        $refreshToken = isset($payload['refresh_token']) ? (string) $payload['refresh_token'] : null;
        $expiresIn = (int) ($payload['expires_in'] ?? 86400);
        $scopeRaw = $payload['scope'] ?? '';
        $grantedScopes = is_array($scopeRaw)
            ? array_values(array_map('strval', $scopeRaw))
            : array_values(array_filter(array_map('trim', explode(',', (string) $scopeRaw))));

        $profile = $this->fetchAccountHolderProfile($accessToken);
        $displayName = $profile['display_name'] ?? ('Business Account ' . substr($openId, 0, 8));

        $attributes = [
            'name' => mb_substr((string) $displayName, 0, 255),
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_at' => now()->addSeconds(max(60, $expiresIn)),
            'granted_scopes' => $grantedScopes,
            'status' => 'connected',
            'metadata' => ['open_id' => $openId],
            'last_verified_at' => now(),
        ];

        if ($connectionId !== null) {
            $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
                ->where('connection_type', 'messaging_account')
                ->findOrFail($connectionId);
            $connection->update($attributes);
            return $connection->fresh();
        }

        return TikTokBusinessConnection::updateOrCreate(
            ['tenant_id' => $tenantId, 'connection_type' => 'messaging_account', 'account_id' => $openId],
            $attributes
        );
    }

    public function connectAccountsApi(int $tenantId, #[\SensitiveParameter] string $code, ?int $connectionId = null): TikTokBusinessConnection
    {
        $response = Http::asJson()->acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
            ->post(self::BUSINESS_API . '/tt_user/oauth2/token/', [
                'client_id' => config('services.tiktok_business.app_id'),
                'client_secret' => config('services.tiktok_business.app_secret'),
                'auth_code' => $code,
                'grant_type' => 'authorization_code',
                'redirect_uri' => config('services.tiktok_business.accounts_redirect_uri'),
            ]);

        $payload = $response->json('data') ?? $response->json();
        $apiCode = $response->json('code');
        if (!$response->successful() || ($apiCode !== null && $apiCode !== 0) || empty($payload['access_token']) || empty($payload['open_id'])) {
            throw new RuntimeException($response->json('message') ?: 'TikTok Accounts API token exchange failed.', $response->status() ?: 422);
        }

        $openId = (string) $payload['open_id'];
        $accessToken = (string) $payload['access_token'];
        $refreshToken = isset($payload['refresh_token']) ? (string) $payload['refresh_token'] : null;
        $expiresIn = (int) ($payload['expires_in'] ?? 86400);
        $scopeRaw = $payload['scope'] ?? '';
        $grantedScopes = is_array($scopeRaw)
            ? array_values(array_map('strval', $scopeRaw))
            : array_values(array_filter(array_map('trim', explode(',', (string) $scopeRaw))));

        $businessProfile = $this->fetchBusinessAccountProfile($accessToken, $openId);
        $basicProfile = empty($businessProfile) ? $this->fetchAccountHolderProfile($accessToken) : [];
        $displayName = $businessProfile['display_name'] ?? $basicProfile['display_name'] ?? ('TikTok Business ' . substr($openId, 0, 8));
        $username = $businessProfile['username'] ?? $basicProfile['username'] ?? null;
        $avatarUrl = $businessProfile['profile_image'] ?? $businessProfile['avatar_url'] ?? $basicProfile['avatar_url'] ?? null;

        $attributes = [
            'name' => mb_substr((string) $displayName, 0, 255),
            'username' => $username ? mb_substr((string) $username, 0, 191) : null,
            'avatar_url' => $avatarUrl ? (string) $avatarUrl : null,
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_at' => now()->addSeconds(max(60, $expiresIn)),
            'granted_scopes' => $grantedScopes,
            'status' => 'connected',
            'metadata' => [
                'open_id' => $openId,
                'profile' => $businessProfile ?: $basicProfile,
            ],
            'last_verified_at' => now(),
        ];

        if ($connectionId !== null) {
            $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
                ->where('connection_type', 'accounts_api')
                ->findOrFail($connectionId);
            $connection->update($attributes);
            return $connection->fresh();
        }

        return TikTokBusinessConnection::updateOrCreate(
            ['tenant_id' => $tenantId, 'connection_type' => 'accounts_api', 'account_id' => $openId],
            $attributes
        );
    }

    public function refreshMessagingToken(TikTokBusinessConnection $connection): bool
    {
        if (!in_array($connection->connection_type, ['messaging_account', 'accounts_api'], true) || !$connection->refresh_token || !$this->appConfigured()) {
            return false;
        }

        $response = Http::asJson()->acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
            ->post(self::BUSINESS_API . '/tt_user/oauth2/token/', [
                'client_id' => config('services.tiktok_business.app_id'),
                'client_secret' => config('services.tiktok_business.app_secret'),
                'grant_type' => 'refresh_token',
                'refresh_token' => $connection->refresh_token,
            ]);

        $payload = $response->json('data') ?? $response->json();
        $apiCode = $response->json('code');
        if (!$response->successful() || ($apiCode !== null && $apiCode !== 0) || empty($payload['access_token'])) {
            $error = $response->json('error') ?? $response->json('message');
            if ($error === 'invalid_grant' || $response->status() === 401) {
                $connection->update([
                    'access_token' => null,
                    'refresh_token' => null,
                    'expires_at' => null,
                    'status' => 'authorization_required',
                ]);
                return false;
            }
            throw new RuntimeException('TikTok Business token refresh failed.', $response->status() ?: 502);
        }

        $scopeRaw = $payload['scope'] ?? $connection->granted_scopes ?? [];
        $grantedScopes = is_array($scopeRaw)
            ? array_values(array_map('strval', $scopeRaw))
            : array_values(array_filter(array_map('trim', explode(',', (string) $scopeRaw))));

        $connection->update([
            'access_token' => (string) $payload['access_token'],
            'refresh_token' => isset($payload['refresh_token']) ? (string) $payload['refresh_token'] : $connection->refresh_token,
            'expires_at' => now()->addSeconds(max(60, (int) ($payload['expires_in'] ?? 86400))),
            'granted_scopes' => $grantedScopes,
            'status' => 'connected',
            'last_verified_at' => now(),
        ]);

        return true;
    }

    public function revokeToken(TikTokBusinessConnection $connection): bool
    {
        if (!$connection->access_token || !$this->appConfigured()) {
            return false;
        }

        try {
            $response = Http::asForm()->acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
                ->post(self::TIKTOK_API . '/oauth/revoke/', [
                    'client_key' => config('services.tiktok_business.app_id'),
                    'client_secret' => config('services.tiktok_business.app_secret'),
                    'token' => $connection->access_token,
                ]);

            return $response->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function verifyAdvertiser(TikTokBusinessConnection $connection): array
    {
        if (!$this->appConfigured()) {
            return ['verified' => false, 'status' => 'pending_app_approval', 'message' => 'TikTok Business App ID and Secret are not configured.'];
        }
        if (!$connection->access_token) {
            $connection->update(['status' => 'authorization_required']);
            return ['verified' => false, 'status' => 'authorization_required', 'message' => 'Advertiser access token missing. Re-authorize your TikTok Advertiser account.'];
        }

        try {
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
                ->get(self::BUSINESS_API . '/oauth2/advertiser/get/', [
                    'app_id' => config('services.tiktok_business.app_id'),
                    'secret' => config('services.tiktok_business.app_secret'),
                    'access_token' => $connection->access_token,
                ]);
        } catch (\Throwable) {
            return ['verified' => false, 'status' => 'api_error', 'message' => 'TikTok Business API did not respond during advertiser verification.'];
        }

        $code = $response->json('code');
        if ($response->status() === 401 || in_array($code, [40102, 40105], true)) {
            $connection->update(['status' => 'token_expired', 'last_verified_at' => now()]);
            return ['verified' => false, 'status' => 'token_expired', 'message' => 'Advertiser access token expired or was revoked. Re-authorize the advertiser.'];
        }
        if ($code === 40001 || $response->status() === 403) {
            $connection->update(['status' => 'permission_missing', 'last_verified_at' => now()]);
            return ['verified' => false, 'status' => 'permission_missing', 'message' => 'Advertiser token lacks Lead Generation permissions.'];
        }
        if (!$response->successful() || $code !== 0) {
            return ['verified' => false, 'status' => 'api_error', 'message' => $response->json('message') ?: 'TikTok Advertiser verification failed.'];
        }

        $advertisers = (array) ($response->json('data.list') ?? []);
        $advertiserIds = array_values(array_filter(array_map(fn ($a) => isset($a['advertiser_id']) ? (string) $a['advertiser_id'] : null, $advertisers)));

        if (empty($advertiserIds)) {
            $connection->update(['status' => 'advertiser_authorization_required', 'advertiser_ids' => [], 'last_verified_at' => now()]);
            return ['verified' => false, 'status' => 'advertiser_authorization_required', 'message' => 'Token is valid, but no authorized TikTok Advertiser accounts were returned.'];
        }

        $connection->update([
            'status' => 'connected',
            'advertiser_ids' => $advertiserIds,
            'metadata' => array_merge($connection->metadata ?? [], ['advertisers' => $advertisers]),
            'last_verified_at' => now(),
        ]);

        return ['verified' => true, 'status' => 'connected', 'message' => 'Advertiser authorization verified (' . count($advertiserIds) . ' advertiser account(s)).', 'advertiser_ids' => $advertiserIds];
    }

    public function verifyMessagingAccount(TikTokBusinessConnection $connection): array
    {
        if (!$this->appConfigured()) {
            return ['verified' => false, 'status' => 'pending_app_approval', 'message' => 'TikTok Business App ID and Secret are not configured.'];
        }
        if (!$connection->access_token) {
            $connection->update(['status' => 'authorization_required']);
            return ['verified' => false, 'status' => 'authorization_required', 'message' => 'Business account-holder token is missing. Authorize your TikTok Business account.'];
        }
        if ($connection->expires_at && $connection->expires_at->isPast()) {
            if (!$connection->refresh_token || !$this->refreshMessagingToken($connection)) {
                $connection->update(['status' => 'token_expired']);
                return ['verified' => false, 'status' => 'token_expired', 'message' => 'Business Messaging token expired. Re-authorize the TikTok account.'];
            }
        }

        try {
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
                ->withHeaders(['Access-Token' => $connection->access_token])
                ->get(self::BUSINESS_API . '/business/message/conversation/list/', [
                    'business_id' => $connection->account_id,
                    'limit' => 1,
                ]);
        } catch (\Throwable) {
            return ['verified' => false, 'status' => 'api_error', 'message' => 'TikTok Business Messaging API did not respond.'];
        }

        $code = $response->json('code');
        if ($response->status() === 401 || in_array($code, [40102, 40105], true)) {
            if ($connection->refresh_token && $this->refreshMessagingToken($connection)) {
                return $this->verifyMessagingAccount($connection->fresh());
            }
            $connection->update(['status' => 'token_expired', 'last_verified_at' => now()]);
            return ['verified' => false, 'status' => 'token_expired', 'message' => 'Business Messaging token expired or invalid.'];
        }

        if ($response->status() === 403 || in_array($code, [40001, 40002, 40301], true)) {
            $msg = (string) ($response->json('message') ?? '');
            $status = str_contains(strtolower($msg), 'sandbox') ? 'sandbox_restricted' : 'pending_app_approval';
            $connection->update(['status' => $status, 'last_verified_at' => now()]);
            return ['verified' => false, 'status' => $status, 'message' => $msg ?: 'Business Messaging requires TikTok app approval or an eligible Business Account.'];
        }

        if (!$response->successful() || $code !== 0) {
            return ['verified' => false, 'status' => 'api_error', 'message' => $response->json('message') ?: 'Business Messaging verification failed.'];
        }

        $status = config('services.tiktok_business.sandbox') ? 'available_for_testing' : 'connected';
        $connection->update(['status' => 'connected', 'last_verified_at' => now()]);

        return ['verified' => true, 'status' => $status, 'message' => 'Business Messaging API verified and accessible.'];
    }

    public function fetchAdvertisers(#[\SensitiveParameter] string $accessToken): array
    {
        try {
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
                ->get(self::BUSINESS_API . '/oauth2/advertiser/get/', [
                    'app_id' => config('services.tiktok_business.app_id'),
                    'secret' => config('services.tiktok_business.app_secret'),
                    'access_token' => $accessToken,
                ]);

            if ($response->successful() && $response->json('code') === 0) {
                return (array) ($response->json('data.list') ?? []);
            }
        } catch (\Throwable) {
            // Handled by caller
        }

        return [];
    }

    public function verifyAccountsApi(TikTokBusinessConnection $connection): array
    {
        if (!$this->appConfigured()) {
            return ['verified' => false, 'status' => 'pending_app_approval', 'message' => 'TikTok Business App ID and Secret are not configured.'];
        }
        if (!$connection->access_token) {
            $connection->update(['status' => 'authorization_required']);
            return ['verified' => false, 'status' => 'authorization_required', 'message' => 'TikTok Accounts API token is missing. Authorize your TikTok account.'];
        }
        if ($connection->expires_at && $connection->expires_at->isPast()) {
            if (!$connection->refresh_token || !$this->refreshMessagingToken($connection)) {
                $connection->update(['status' => 'token_expired']);
                return ['verified' => false, 'status' => 'token_expired', 'message' => 'TikTok Accounts API token expired. Re-authorize your account.'];
            }
            $connection->refresh();
        }

        try {
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
                ->withHeaders(['Access-Token' => $connection->access_token])
                ->get(self::BUSINESS_API . '/business/get/', [
                    'business_id' => $connection->account_id,
                    'fields' => json_encode(['display_name', 'username', 'profile_image', 'followers_count']),
                ]);
        } catch (\Throwable) {
            return ['verified' => false, 'status' => 'api_error', 'message' => 'TikTok Accounts API did not respond.'];
        }

        $code = $response->json('code');
        if ($response->status() === 401 || in_array($code, [40102, 40105], true)) {
            if ($connection->refresh_token && $this->refreshMessagingToken($connection)) {
                return $this->verifyAccountsApi($connection->fresh());
            }
            $connection->update(['status' => 'token_expired', 'last_verified_at' => now()]);
            return ['verified' => false, 'status' => 'token_expired', 'message' => 'TikTok Accounts API token expired or invalid.'];
        }

        if ($response->status() === 403 || in_array($code, [40001, 40002, 40301], true)) {
            $msg = (string) ($response->json('message') ?? '');
            $status = str_contains(strtolower($msg), 'sandbox') ? 'sandbox_restricted' : 'pending_app_approval';
            $connection->update(['status' => $status, 'last_verified_at' => now()]);
            return ['verified' => false, 'status' => $status, 'message' => $msg ?: 'TikTok Accounts API requires Accounts API Access approval.'];
        }

        if (!$response->successful() || $code !== 0) {
            return ['verified' => false, 'status' => 'api_error', 'message' => $response->json('message') ?: 'TikTok Accounts API verification failed.'];
        }

        $profile = (array) ($response->json('data') ?? []);
        $updates = ['status' => 'connected', 'last_verified_at' => now()];
        if (!empty($profile['display_name'])) {
            $updates['name'] = mb_substr((string) $profile['display_name'], 0, 255);
        }
        if (!empty($profile['username'])) {
            $updates['username'] = mb_substr((string) $profile['username'], 0, 191);
        }
        if (!empty($profile['profile_image']) || !empty($profile['avatar_url'])) {
            $updates['avatar_url'] = (string) ($profile['profile_image'] ?? $profile['avatar_url']);
        }
        $updates['metadata'] = array_merge($connection->metadata ?? [], ['profile' => $profile]);
        $connection->update($updates);

        $status = config('services.tiktok_business.sandbox') && !config('services.tiktok_business.accounts_approved')
            ? 'available_for_testing'
            : 'connected';

        return ['verified' => true, 'status' => $status, 'message' => 'TikTok Accounts API verified and accessible.'];
    }

    private function fetchBusinessAccountProfile(#[\SensitiveParameter] string $accessToken, string $businessId): array
    {
        try {
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
                ->withHeaders(['Access-Token' => $accessToken])
                ->get(self::BUSINESS_API . '/business/get/', [
                    'business_id' => $businessId,
                    'fields' => json_encode(['display_name', 'username', 'profile_image', 'followers_count']),
                ]);
            if ($response->successful() && $response->json('code') === 0) {
                return (array) ($response->json('data') ?? []);
            }
        } catch (\Throwable) {
            // Optional enrichment if Accounts API approval is still pending
        }

        return [];
    }

    private function fetchAccountHolderProfile(#[\SensitiveParameter] string $accessToken): array
    {
        try {
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
                ->withToken($accessToken)
                ->get(self::TIKTOK_API . '/user/info/', ['fields' => 'open_id,display_name,avatar_url,username']);
            if ($response->successful() && $response->json('error.code') === 'ok') {
                return (array) ($response->json('data.user') ?? []);
            }
        } catch (\Throwable) {
            // Optional enrichment
        }

        return [];
    }

    private function validRedirect(?string $url, string $expectedPath): bool
    {
        return is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL)
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_PATH) === $expectedPath
            && !strpbrk($url, '?#');
    }
}

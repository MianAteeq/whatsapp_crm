<?php

namespace App\Modules\Ecommerce\Services\Zid;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Services\AddonEntitlementService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class ZidOAuthService
{
    public function __construct(
        protected ZidApiClient $client,
        protected AddonEntitlementService $entitlements
    ) {}

    public function createAuthorizationUrl(int $tenantId, int $userId): string
    {
        $this->entitlements->assertCanConnectStore($tenantId, 'zid');

        $clientId = (string) config('services.zid.client_id');
        $redirectUri = (string) config('services.zid.redirect_uri');
        if ($clientId === '' || $redirectUri === '') {
            throw new RuntimeException('Zid OAuth is not configured. Set ZID_CLIENT_ID and ZID_REDIRECT_URI in .env.');
        }

        $state = Str::random(48);
        $digest = hash('sha256', $state);

        Cache::put("zid_oauth_state:{$digest}", [
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'provider' => 'zid',
        ], now()->addMinutes(10));

        $oauthUrl = rtrim((string) config('services.zid.oauth_url', 'https://oauth.zid.sa'), '/');
        $query = http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'state' => $state,
        ]);

        return "{$oauthUrl}/oauth/authorize?{$query}";
    }

    /**
     * Public Installation URL entry point for Zid App Market / App Review.
     * Redirects the merchant straight to Zid's OAuth authorization page.
     */
    public function createMarketplaceInstallUrl(): string
    {
        $clientId = (string) config('services.zid.client_id');
        $redirectUri = (string) config('services.zid.redirect_uri');
        if ($clientId === '' || $redirectUri === '') {
            throw new RuntimeException('Zid OAuth is not configured. Set ZID_CLIENT_ID and ZID_REDIRECT_URI in .env.');
        }

        $state = Str::random(48);
        $digest = hash('sha256', $state);

        Cache::put("zid_oauth_state:{$digest}", [
            'source' => 'zid_marketplace',
            'provider' => 'zid',
        ], now()->addMinutes(15));

        $oauthUrl = rtrim((string) config('services.zid.oauth_url', 'https://oauth.zid.sa'), '/');
        $query = http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'state' => $state,
        ]);

        return "{$oauthUrl}/oauth/authorize?{$query}";
    }

    public function exchangeCode(string $code): array
    {
        $oauthUrl = rtrim((string) config('services.zid.oauth_url', 'https://oauth.zid.sa'), '/');

        $response = Http::acceptJson()
            ->asJson()
            ->timeout(20)
            ->post("{$oauthUrl}/oauth/token", [
                'grant_type' => 'authorization_code',
                'client_id' => config('services.zid.client_id'),
                'client_secret' => config('services.zid.client_secret'),
                'redirect_uri' => config('services.zid.redirect_uri'),
                'code' => $code,
            ]);

        if (!$response->successful()) {
            $err = $response->json('error_description') ?? $response->json('message') ?? "HTTP {$response->status()}";
            throw new RuntimeException("Zid OAuth token exchange failed: {$err}");
        }

        return $response->json() ?? [];
    }

    public function handleCallback(string $code, string $state): EcommerceIntegration
    {
        $digest = hash('sha256', $state);
        $context = Cache::pull("zid_oauth_state:{$digest}");

        if (!$context || (empty($context['tenant_id']) && ($context['source'] ?? '') !== 'zid_marketplace')) {
            throw new RuntimeException('Invalid or expired Zid OAuth state.');
        }

        $tenantId = (int) ($context['tenant_id'] ?? 0);
        $tokenData = $this->exchangeCode($code);

        $accessToken = (string) ($tokenData['access_token'] ?? '');
        $authorizationToken = (string) ($tokenData['authorization'] ?? '');
        if ($accessToken === '' || $authorizationToken === '') {
            throw new RuntimeException('Zid did not return both required tokens (access_token and authorization).');
        }

        $expiresIn = (int) ($tokenData['expires_in'] ?? 31536000);
        $scopes = !empty($tokenData['scope'])
            ? (is_array($tokenData['scope']) ? $tokenData['scope'] : preg_split('/\s+/', trim((string) $tokenData['scope'])))
            : [];

        $temp = new EcommerceIntegration([
            'tenant_id' => $tenantId ?: null,
            'provider' => 'zid',
            'access_token' => $accessToken,
            'authorization_token' => $authorizationToken,
            'refresh_token' => $tokenData['refresh_token'] ?? null,
            'token_expires_at' => now()->addSeconds($expiresIn),
        ]);

        $profile = $this->client->request($temp, 'GET', '/v1/managers/account/profile', [], ['include_store_id' => false]);
        $user = $profile['user'] ?? $profile['data'] ?? $profile;
        $store = $user['store'] ?? $profile['store'] ?? [];

        $storeId = (string) ($store['id'] ?? $user['store_id'] ?? '');
        if ($storeId === '' || !ctype_digit($storeId)) {
            throw new RuntimeException('Unable to retrieve numeric Zid Store-Id from manager profile.');
        }

        $storeName = (string) ($store['title'] ?? $store['name'] ?? 'Zid Store');
        $storeDomain = (string) ($store['url'] ?? $store['domain'] ?? '');
        $currency = (string) ($store['currency']['code'] ?? $store['currency'] ?? 'SAR');

        if ($tenantId === 0) {
            $existingByStore = EcommerceIntegration::withTrashed()
                ->where('provider', 'zid')
                ->where('store_id', $storeId)
                ->first();

            if ($existingByStore) {
                $existingByStore->update([
                    'store_name' => $storeName,
                    'store_domain' => $storeDomain,
                    'access_token' => $accessToken,
                    'authorization_token' => $authorizationToken,
                    'refresh_token' => $tokenData['refresh_token'] ?? null,
                    'token_expires_at' => now()->addSeconds($expiresIn),
                    'scopes' => $scopes,
                    'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
                    'deleted_at' => null,
                ]);

                return $existingByStore->fresh();
            }

            $installToken = Str::random(48);
            Cache::put("zid_pending_install:{$installToken}", [
                'store_id' => $storeId,
                'store_name' => $storeName,
                'store_domain' => $storeDomain,
                'currency' => $currency,
                'access_token' => $accessToken,
                'authorization_token' => $authorizationToken,
                'refresh_token' => $tokenData['refresh_token'] ?? null,
                'token_expires_at' => now()->addSeconds($expiresIn)->toIso8601String(),
                'scopes' => $scopes,
            ], now()->addMinutes(15));

            throw new RuntimeException("PENDING_ZID_INSTALL:{$installToken}");
        }

        $existing = EcommerceIntegration::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('provider', 'zid')
            ->where('store_id', $storeId)
            ->first();

        if (!$existing || $existing->connection_status !== EcommerceIntegration::STATUS_CONNECTED) {
            $this->entitlements->assertCanConnectStore($tenantId, 'zid', $storeId);
        }

        return EcommerceIntegration::withTrashed()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'provider' => 'zid',
                'store_id' => $storeId,
            ],
            [
                'store_name' => $storeName,
                'store_domain' => $storeDomain,
                'access_token' => $accessToken,
                'authorization_token' => $authorizationToken,
                'refresh_token' => $tokenData['refresh_token'] ?? null,
                'token_expires_at' => now()->addSeconds($expiresIn),
                'scopes' => $scopes,
                'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
                'deleted_at' => null,
                'settings' => array_merge($existing?->settings ?? [], [
                    'currency' => $currency,
                    'auto_sync' => true,
                ]),
            ]
        );
    }

    public function disconnect(EcommerceIntegration $integration): bool
    {
        $integration->update([
            'access_token' => null,
            'authorization_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'webhook_username' => null,
            'webhook_password' => null,
            'connection_status' => EcommerceIntegration::STATUS_DISCONNECTED,
        ]);

        return true;
    }
}

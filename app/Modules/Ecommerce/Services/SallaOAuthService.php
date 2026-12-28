<?php

namespace App\Modules\Ecommerce\Services;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

class SallaOAuthService
{
    public function __construct(
        protected EcommerceProviderManager $providers,
        protected AddonEntitlementService $entitlements
    ) {}

    public function createAuthorizationUrl(int $tenantId, int $userId): string
    {
        $this->entitlements->assertCanConnectStore($tenantId, 'salla');

        $state = Str::random(48);
        $digest = hash('sha256', $state);

        Cache::put("salla_oauth_state:{$digest}", [
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'provider' => 'salla',
        ], now()->addMinutes(10));

        return $this->providers->driver('salla')->getAuthorizationUrl($state);
    }

    public function handleCallback(string $code, string $state): EcommerceIntegration
    {
        $digest = hash('sha256', $state);
        $context = Cache::pull("salla_oauth_state:{$digest}");

        if (!$context || empty($context['tenant_id'])) {
            throw new RuntimeException('Invalid or expired Salla OAuth state.');
        }

        $tenantId = (int) $context['tenant_id'];
        $driver = $this->providers->driver('salla');
        $tokenData = $driver->exchangeAuthorizationCode($code);

        $accessToken = (string) ($tokenData['access_token'] ?? '');
        if ($accessToken === '') {
            throw new RuntimeException('Salla did not return a valid access token.');
        }

        $expiresIn = (int) ($tokenData['expires_in'] ?? 1209600);
        $scopes = !empty($tokenData['scope'])
            ? preg_split('/\s+/', trim((string) $tokenData['scope']))
            : [];

        $temp = new EcommerceIntegration([
            'tenant_id' => $tenantId,
            'provider' => 'salla',
            'access_token' => $accessToken,
            'refresh_token' => $tokenData['refresh_token'] ?? null,
            'token_expires_at' => now()->addSeconds($expiresIn),
        ]);

        $storeInfo = $driver->getStoreInformation($temp);
        $storeId = $storeInfo['store_id'] ?: ('salla_' . Str::random(8));

        // Enforce store limit if this is a brand new store connection
        $existing = EcommerceIntegration::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('provider', 'salla')
            ->where('store_id', $storeId)
            ->first();

        if (!$existing || $existing->connection_status !== EcommerceIntegration::STATUS_CONNECTED) {
            $this->entitlements->assertCanConnectStore($tenantId, 'salla', $storeId);
        }

        $integration = EcommerceIntegration::withTrashed()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'provider' => 'salla',
                'store_id' => $storeId,
            ],
            [
                'store_name' => $storeInfo['store_name'],
                'store_domain' => $storeInfo['store_domain'],
                'access_token' => $accessToken,
                'refresh_token' => $tokenData['refresh_token'] ?? null,
                'token_expires_at' => now()->addSeconds($expiresIn),
                'scopes' => $scopes,
                'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
                'deleted_at' => null,
                'settings' => array_merge($existing?->settings ?? [], [
                    'currency' => $storeInfo['currency'] ?? 'SAR',
                    'auto_sync' => true,
                ]),
            ]
        );

        return $integration;
    }

    public function disconnect(EcommerceIntegration $integration): bool
    {
        $driver = $this->providers->driver($integration->provider);
        $webhookIds = $integration->settings['webhook_ids'] ?? [];
        if (!empty($webhookIds)) {
            $driver->deleteWebhooks($integration, $webhookIds);
        }

        return $driver->revokeAccess($integration);
    }
}

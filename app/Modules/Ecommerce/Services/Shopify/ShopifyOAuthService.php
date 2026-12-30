<?php

namespace App\Modules\Ecommerce\Services\Shopify;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Services\AddonEntitlementService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class ShopifyOAuthService
{
    public function __construct(
        protected ShopifyApiClient $client,
        protected AddonEntitlementService $entitlements
    ) {}

    public function normalizeShopDomain(string $shop): string
    {
        $clean = strtolower(trim($shop));
        $clean = preg_replace('#^https?://#', '', $clean);
        $clean = explode('/', (string) $clean)[0];
        $clean = rtrim((string) $clean, '/');

        if ($clean !== '' && !str_contains($clean, '.')) {
            $clean .= '.myshopify.com';
        }

        return $clean;
    }

    public function assertValidShopDomain(string $shop): string
    {
        $normalized = $this->normalizeShopDomain($shop);
        if (!preg_match('/^[a-z0-9][a-z0-9\-]*\.myshopify\.com$/', $normalized)) {
            throw new RuntimeException('Invalid Shopify store domain. Expected format: your-store.myshopify.com');
        }

        return $normalized;
    }

    public function createAuthorizationUrl(int $tenantId, int $userId, string $shopDomain, array $scopes = []): string
    {
        $shop = $this->assertValidShopDomain($shopDomain);
        $this->entitlements->assertCanConnectStore($tenantId, 'shopify');

        $clientId = (string) config('services.shopify.client_id');
        $redirectUri = (string) config('services.shopify.redirect_uri');
        if ($clientId === '' || $redirectUri === '') {
            throw new RuntimeException('Shopify OAuth is not configured. Set SHOPIFY_CLIENT_ID and SHOPIFY_REDIRECT_URI.');
        }

        $state = Str::random(48);
        $digest = hash('sha256', $state);

        Cache::put("shopify_oauth_state:{$digest}", [
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'shop' => $shop,
            'provider' => 'shopify',
        ], now()->addMinutes(15));

        $scopeList = !empty($scopes)
            ? implode(',', $scopes)
            : (string) config('services.shopify.scopes', 'read_customers,read_orders,read_products,read_fulfillments,read_inventory');

        $query = http_build_query([
            'client_id' => $clientId,
            'scope' => $scopeList,
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ]);

        return "https://{$shop}/admin/oauth/authorize?{$query}";
    }

    public function verifyCallbackHmac(array $queryParams): bool
    {
        $hmac = (string) ($queryParams['hmac'] ?? '');
        $secret = (string) config('services.shopify.client_secret');
        if ($hmac === '' || $secret === '') {
            return false;
        }

        unset($queryParams['hmac']);
        ksort($queryParams);

        $parts = [];
        foreach ($queryParams as $key => $value) {
            $parts[] = $key . '=' . (is_array($value) ? implode(',', $value) : (string) $value);
        }
        $message = implode('&', $parts);
        $computed = hash_hmac('sha256', $message, $secret);

        return hash_equals($computed, $hmac);
    }

    public function exchangeCode(string $shopDomain, string $code): array
    {
        $shop = $this->assertValidShopDomain($shopDomain);

        $response = Http::acceptJson()
            ->asJson()
            ->timeout(20)
            ->post("https://{$shop}/admin/oauth/access_token", [
                'client_id' => config('services.shopify.client_id'),
                'client_secret' => config('services.shopify.client_secret'),
                'code' => $code,
            ]);

        if (!$response->successful()) {
            $err = $response->json('error_description') ?? $response->json('error') ?? "HTTP {$response->status()}";
            throw new RuntimeException("Shopify OAuth token exchange failed: {$err}");
        }

        return $response->json() ?? [];
    }

    public function handleCallback(array $queryParams): EcommerceIntegration
    {
        if (!$this->verifyCallbackHmac($queryParams)) {
            throw new RuntimeException('Invalid Shopify OAuth HMAC signature.');
        }

        $code = (string) ($queryParams['code'] ?? '');
        $state = (string) ($queryParams['state'] ?? '');
        $shop = $this->assertValidShopDomain((string) ($queryParams['shop'] ?? ''));

        $digest = hash('sha256', $state);
        $context = Cache::pull("shopify_oauth_state:{$digest}");

        if (!$context || empty($context['tenant_id']) || ($context['shop'] ?? '') !== $shop) {
            throw new RuntimeException('Invalid or expired Shopify OAuth state.');
        }

        $tenantId = (int) $context['tenant_id'];
        $tokenData = $this->exchangeCode($shop, $code);
        $accessToken = (string) ($tokenData['access_token'] ?? '');
        if ($accessToken === '') {
            throw new RuntimeException('Shopify did not return an access_token.');
        }

        $scopes = !empty($tokenData['scope'])
            ? array_values(array_filter(array_map('trim', explode(',', (string) $tokenData['scope']))))
            : [];
        $apiVersion = (string) config('services.shopify.api_version', '2025-01');

        $temp = new EcommerceIntegration([
            'tenant_id' => $tenantId,
            'provider' => 'shopify',
            'store_domain' => $shop,
            'access_token' => $accessToken,
            'api_version' => $apiVersion,
        ]);

        $shopData = $this->client->graphql($temp, <<<'GRAPHQL'
            query {
                shop {
                    id
                    name
                    myshopifyDomain
                    currencyCode
                    primaryDomain {
                        url
                    }
                }
            }
        GRAPHQL);

        $shopInfo = $shopData['shop'] ?? [];
        $rawShopId = (string) ($shopInfo['id'] ?? $shop);
        $storeId = str_contains($rawShopId, '/') ? basename($rawShopId) : $rawShopId;
        $storeName = (string) ($shopInfo['name'] ?? $shop);
        $myshopifyDomain = (string) ($shopInfo['myshopifyDomain'] ?? $shop);
        $currency = (string) ($shopInfo['currencyCode'] ?? 'USD');

        $existing = EcommerceIntegration::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('provider', 'shopify')
            ->where('store_id', $storeId)
            ->first();

        if (!$existing || $existing->connection_status !== EcommerceIntegration::STATUS_CONNECTED) {
            $this->entitlements->assertCanConnectStore($tenantId, 'shopify', $storeId);
        }

        return EcommerceIntegration::withTrashed()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'provider' => 'shopify',
                'store_id' => $storeId,
            ],
            [
                'store_name' => $storeName,
                'store_domain' => $myshopifyDomain,
                'access_token' => $accessToken,
                'scopes' => $scopes,
                'api_version' => $apiVersion,
                'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
                'deleted_at' => null,
                'settings' => array_merge($existing?->settings ?? [], [
                    'currency' => $currency,
                    'primary_url' => $shopInfo['primaryDomain']['url'] ?? "https://{$myshopifyDomain}",
                    'auto_sync' => true,
                ]),
            ]
        );
    }

    public function disconnect(EcommerceIntegration $integration): bool
    {
        $integration->update([
            'access_token' => null,
            'connection_status' => EcommerceIntegration::STATUS_DISCONNECTED,
        ]);

        return true;
    }
}

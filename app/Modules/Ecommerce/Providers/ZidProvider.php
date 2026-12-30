<?php

namespace App\Modules\Ecommerce\Providers;

use App\Modules\Ecommerce\Contracts\EcommerceProviderInterface;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Services\Zid\ZidApiClient;
use App\Modules\Ecommerce\Services\Zid\ZidCartService;
use App\Modules\Ecommerce\Services\Zid\ZidCustomerService;
use App\Modules\Ecommerce\Services\Zid\ZidNormalizer;
use App\Modules\Ecommerce\Services\Zid\ZidOAuthService;
use App\Modules\Ecommerce\Services\Zid\ZidOrderService;
use App\Modules\Ecommerce\Services\Zid\ZidPaymentService;
use App\Modules\Ecommerce\Services\Zid\ZidWebhookService;

class ZidProvider implements EcommerceProviderInterface
{
    public function __construct(
        protected ZidApiClient $client,
        protected ZidOAuthService $oauth,
        protected ZidCustomerService $customers,
        protected ZidOrderService $orders,
        protected ZidPaymentService $payments,
        protected ZidCartService $carts,
        protected ZidWebhookService $webhooks,
        protected ZidNormalizer $normalizer
    ) {}

    public function getProviderKey(): string
    {
        return 'zid';
    }

    public function getCapabilities(): array
    {
        return [
            'oauth' => true,
            'token_refresh' => true,
            'customers_sync' => true,
            'orders_sync' => true,
            'payments_sync' => true,
            'abandoned_carts_sync' => true,
            'webhooks' => true,
            'webhook_health' => true,
            'available' => true,
            'status' => 'active',
        ];
    }

    public function getAuthorizationUrl(string $state, array $scopes = []): string
    {
        $oauthUrl = rtrim((string) config('services.zid.oauth_url', 'https://oauth.zid.sa'), '/');
        $query = http_build_query([
            'client_id' => config('services.zid.client_id'),
            'redirect_uri' => config('services.zid.redirect_uri'),
            'response_type' => 'code',
            'state' => $state,
        ]);

        return "{$oauthUrl}/oauth/authorize?{$query}";
    }

    public function exchangeAuthorizationCode(string $code): array
    {
        return $this->oauth->exchangeCode($code);
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        return $this->client->refreshTokenPayload($refreshToken);
    }

    public function revokeAccess(EcommerceIntegration $integration): bool
    {
        return $this->oauth->disconnect($integration);
    }

    public function getStoreInformation(EcommerceIntegration $integration): array
    {
        $profile = $this->client->request($integration, 'GET', '/v1/managers/account/profile', [], ['include_store_id' => false]);
        $user = $profile['user'] ?? $profile['data'] ?? $profile;
        $store = $user['store'] ?? $profile['store'] ?? [];

        return [
            'store_id' => (string) ($store['id'] ?? $user['store_id'] ?? $integration->store_id ?? ''),
            'store_name' => (string) ($store['title'] ?? $store['name'] ?? 'Zid Store'),
            'store_domain' => (string) ($store['url'] ?? $store['domain'] ?? ''),
            'currency' => (string) ($store['currency']['code'] ?? $store['currency'] ?? 'SAR'),
            'raw' => $profile,
        ];
    }

    public function getCustomers(EcommerceIntegration $integration, array $params = []): array
    {
        return $this->customers->list($integration, $params);
    }

    public function getOrders(EcommerceIntegration $integration, array $params = []): array
    {
        return $this->orders->list($integration, $params);
    }

    public function getOrderDetails(EcommerceIntegration $integration, string $externalOrderId): array
    {
        return $this->orders->details($integration, $externalOrderId);
    }

    public function getPayments(EcommerceIntegration $integration, array $params = []): array
    {
        return $this->payments->listFromOrders($integration, $params);
    }

    public function getAbandonedCarts(EcommerceIntegration $integration, array $params = []): array
    {
        return $this->carts->list($integration, $params);
    }

    public function registerWebhooks(EcommerceIntegration $integration, string $webhookUrl, array $events = []): array
    {
        return $this->webhooks->registerStoreWebhooks($integration, $webhookUrl, $events);
    }

    public function deleteWebhooks(EcommerceIntegration $integration, array $webhookIds = []): bool
    {
        return $this->webhooks->deleteWebhooks($integration, $webhookIds);
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        // Per-store Basic Auth verification is performed in ZidWebhookController via ZidWebhookService::verifyBasicAuth.
        return false;
    }

    public function normalizeCustomer(array $raw): array
    {
        return $this->normalizer->normalizeCustomer($raw);
    }

    public function normalizeOrder(array $raw): array
    {
        return $this->normalizer->normalizeOrder($raw);
    }

    public function normalizePayment(array $raw): array
    {
        return $this->normalizer->normalizePayment($raw);
    }

    public function normalizeAbandonedCart(array $raw): array
    {
        return $this->normalizer->normalizeAbandonedCart($raw);
    }
}

<?php

namespace App\Modules\Ecommerce\Providers;

use App\Modules\Ecommerce\Contracts\EcommerceProviderInterface;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Services\Shopify\ShopifyAbandonedCheckoutService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyApiClient;
use App\Modules\Ecommerce\Services\Shopify\ShopifyCustomerService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyNormalizer;
use App\Modules\Ecommerce\Services\Shopify\ShopifyOAuthService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyOrderService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyPaymentService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyProductService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyWebhookService;

class ShopifyProvider implements EcommerceProviderInterface
{
    public function __construct(
        protected ShopifyApiClient $client,
        protected ShopifyOAuthService $oauth,
        protected ShopifyCustomerService $customers,
        protected ShopifyOrderService $orders,
        protected ShopifyProductService $products,
        protected ShopifyPaymentService $payments,
        protected ShopifyAbandonedCheckoutService $abandonedCheckouts,
        protected ShopifyWebhookService $webhooks,
        protected ShopifyNormalizer $normalizer
    ) {}

    public function getProviderKey(): string
    {
        return 'shopify';
    }

    public function getCapabilities(): array
    {
        return [
            'oauth' => true,
            'requires_shop_domain' => true,
            'token_refresh' => false,
            'customers_sync' => true,
            'orders_sync' => true,
            'products_sync' => true,
            'payments_sync' => true,
            'fulfillments_sync' => true,
            'abandoned_carts_sync' => true,
            'webhooks' => true,
            'webhook_health' => true,
            'available' => true,
            'status' => 'active',
        ];
    }

    public function getAuthorizationUrl(string $state, array $scopes = []): string
    {
        throw new \RuntimeException('Shopify requires a myshopify.com store domain to build the OAuth URL.');
    }

    public function exchangeAuthorizationCode(string $code): array
    {
        throw new \RuntimeException('Shopify token exchange requires the shop domain via ShopifyOAuthService.');
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        return [];
    }

    public function revokeAccess(EcommerceIntegration $integration): bool
    {
        $this->webhooks->deleteWebhooks($integration);
        return $this->oauth->disconnect($integration);
    }

    public function getStoreInformation(EcommerceIntegration $integration): array
    {
        $data = $this->client->graphql($integration, <<<'GRAPHQL'
            query {
                shop {
                    id
                    name
                    myshopifyDomain
                    currencyCode
                    primaryDomain { url }
                }
            }
        GRAPHQL);

        $shop = $data['shop'] ?? [];
        return [
            'store_id' => $this->normalizer->stripGid((string) ($shop['id'] ?? $integration->store_id)),
            'store_name' => (string) ($shop['name'] ?? $integration->store_name ?? 'Shopify Store'),
            'store_domain' => (string) ($shop['myshopifyDomain'] ?? $integration->store_domain ?? ''),
            'currency' => (string) ($shop['currencyCode'] ?? 'USD'),
            'raw' => $data,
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
        return $this->abandonedCheckouts->list($integration, $params);
    }

    public function getProducts(EcommerceIntegration $integration, array $params = []): array
    {
        return $this->products->list($integration, $params);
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
        return $this->webhooks->verifyHmac($rawBody, $headers);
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
        return $this->normalizer->normalizeAbandonedCheckout($raw);
    }
}

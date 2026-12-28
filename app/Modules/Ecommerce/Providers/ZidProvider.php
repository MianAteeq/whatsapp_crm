<?php

namespace App\Modules\Ecommerce\Providers;

use App\Modules\Ecommerce\Contracts\EcommerceProviderInterface;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use RuntimeException;

class ZidProvider implements EcommerceProviderInterface
{
    public function getProviderKey(): string
    {
        return 'zid';
    }

    public function getCapabilities(): array
    {
        return [
            'oauth' => false,
            'token_refresh' => false,
            'customers_sync' => false,
            'orders_sync' => false,
            'payments_sync' => false,
            'abandoned_carts_sync' => false,
            'webhooks' => false,
            'available' => false,
            'status' => 'coming_soon',
        ];
    }

    public function getAuthorizationUrl(string $state, array $scopes = []): string
    {
        throw new RuntimeException('Zid integration is coming soon.');
    }

    public function exchangeAuthorizationCode(string $code): array
    {
        throw new RuntimeException('Zid integration is coming soon.');
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        throw new RuntimeException('Zid integration is coming soon.');
    }

    public function revokeAccess(EcommerceIntegration $integration): bool
    {
        return false;
    }

    public function getStoreInformation(EcommerceIntegration $integration): array
    {
        throw new RuntimeException('Zid integration is coming soon.');
    }

    public function getCustomers(EcommerceIntegration $integration, array $params = []): array
    {
        return ['data' => []];
    }

    public function getOrders(EcommerceIntegration $integration, array $params = []): array
    {
        return ['data' => []];
    }

    public function getOrderDetails(EcommerceIntegration $integration, string $externalOrderId): array
    {
        return ['data' => []];
    }

    public function getPayments(EcommerceIntegration $integration, array $params = []): array
    {
        return ['data' => []];
    }

    public function getAbandonedCarts(EcommerceIntegration $integration, array $params = []): array
    {
        return ['data' => []];
    }

    public function registerWebhooks(EcommerceIntegration $integration, string $webhookUrl, array $events = []): array
    {
        return [];
    }

    public function deleteWebhooks(EcommerceIntegration $integration, array $webhookIds = []): bool
    {
        return false;
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return false;
    }

    public function normalizeCustomer(array $raw): array
    {
        return $raw;
    }

    public function normalizeOrder(array $raw): array
    {
        return $raw;
    }

    public function normalizePayment(array $raw): array
    {
        return $raw;
    }

    public function normalizeAbandonedCart(array $raw): array
    {
        return $raw;
    }
}

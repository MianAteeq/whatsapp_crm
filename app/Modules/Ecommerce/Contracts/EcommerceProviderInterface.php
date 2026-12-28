<?php

namespace App\Modules\Ecommerce\Contracts;

use App\Modules\Ecommerce\Models\EcommerceIntegration;

interface EcommerceProviderInterface
{
    public function getProviderKey(): string;

    public function getCapabilities(): array;

    public function getAuthorizationUrl(string $state, array $scopes = []): string;

    public function exchangeAuthorizationCode(string $code): array;

    public function refreshAccessToken(string $refreshToken): array;

    public function revokeAccess(EcommerceIntegration $integration): bool;

    public function getStoreInformation(EcommerceIntegration $integration): array;

    public function getCustomers(EcommerceIntegration $integration, array $params = []): array;

    public function getOrders(EcommerceIntegration $integration, array $params = []): array;

    public function getOrderDetails(EcommerceIntegration $integration, string $externalOrderId): array;

    public function getPayments(EcommerceIntegration $integration, array $params = []): array;

    public function getAbandonedCarts(EcommerceIntegration $integration, array $params = []): array;

    public function registerWebhooks(EcommerceIntegration $integration, string $webhookUrl, array $events = []): array;

    public function deleteWebhooks(EcommerceIntegration $integration, array $webhookIds = []): bool;

    public function verifyWebhook(string $rawBody, array $headers): bool;

    public function normalizeCustomer(array $raw): array;

    public function normalizeOrder(array $raw): array;

    public function normalizePayment(array $raw): array;

    public function normalizeAbandonedCart(array $raw): array;
}

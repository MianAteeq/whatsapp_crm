<?php

namespace App\Modules\Ecommerce\Providers;

use App\Modules\Ecommerce\Contracts\EcommerceProviderInterface;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SallaProvider implements EcommerceProviderInterface
{
    public function getProviderKey(): string
    {
        return 'salla';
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
            'available' => true,
            'status' => 'active',
        ];
    }

    public function getAuthorizationUrl(string $state, array $scopes = []): string
    {
        $accountsUrl = rtrim((string) config('services.salla.accounts_url', 'https://accounts.salla.sa'), '/');
        $defaultScopes = (string) config('services.salla.scopes', 'offline_access');
        $scopeString = !empty($scopes) ? implode(' ', $scopes) : $defaultScopes;

        $query = http_build_query([
            'client_id' => config('services.salla.client_id'),
            'redirect_uri' => config('services.salla.redirect_uri'),
            'response_type' => 'code',
            'scope' => $scopeString,
            'state' => $state,
        ]);

        return "{$accountsUrl}/oauth2/auth?{$query}";
    }

    public function exchangeAuthorizationCode(string $code): array
    {
        $accountsUrl = rtrim((string) config('services.salla.accounts_url', 'https://accounts.salla.sa'), '/');

        $response = Http::asForm()
            ->timeout(20)
            ->post("{$accountsUrl}/oauth2/token", [
                'client_id' => config('services.salla.client_id'),
                'client_secret' => config('services.salla.client_secret'),
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => config('services.salla.redirect_uri'),
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('Salla OAuth token exchange failed: ' . ($response->json('error_description') ?: $response->json('message') ?: $response->status()));
        }

        return $response->json() ?? [];
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $accountsUrl = rtrim((string) config('services.salla.accounts_url', 'https://accounts.salla.sa'), '/');

        $response = Http::asForm()
            ->timeout(20)
            ->post("{$accountsUrl}/oauth2/token", [
                'client_id' => config('services.salla.client_id'),
                'client_secret' => config('services.salla.client_secret'),
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('Salla token refresh failed: ' . ($response->json('error_description') ?: $response->json('message') ?: $response->status()));
        }

        return $response->json() ?? [];
    }

    public function revokeAccess(EcommerceIntegration $integration): bool
    {
        // Salla revokes merchant tokens via app uninstall / dashboard; clear local credentials cleanly.
        $integration->update([
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'connection_status' => EcommerceIntegration::STATUS_DISCONNECTED,
        ]);

        return true;
    }

    public function getStoreInformation(EcommerceIntegration $integration): array
    {
        $payload = $this->request($integration, 'GET', '/store/info');
        $data = $payload['data'] ?? $payload;

        return [
            'store_id' => (string) ($data['id'] ?? $data['merchant']['id'] ?? ''),
            'store_name' => (string) ($data['name'] ?? $data['merchant']['name'] ?? 'Salla Store'),
            'store_domain' => (string) ($data['domain'] ?? $data['url'] ?? ''),
            'currency' => (string) ($data['currency'] ?? 'SAR'),
            'raw' => $data,
        ];
    }

    public function getCustomers(EcommerceIntegration $integration, array $params = []): array
    {
        return $this->request($integration, 'GET', '/customers', $params);
    }

    public function getOrders(EcommerceIntegration $integration, array $params = []): array
    {
        return $this->request($integration, 'GET', '/orders', $params);
    }

    public function getOrderDetails(EcommerceIntegration $integration, string $externalOrderId): array
    {
        return $this->request($integration, 'GET', "/orders/{$externalOrderId}");
    }

    public function getPayments(EcommerceIntegration $integration, array $params = []): array
    {
        return $this->request($integration, 'GET', '/transactions', $params);
    }

    public function getAbandonedCarts(EcommerceIntegration $integration, array $params = []): array
    {
        return $this->request($integration, 'GET', '/carts/abandoned', $params);
    }

    public function registerWebhooks(EcommerceIntegration $integration, string $webhookUrl, array $events = []): array
    {
        $targetEvents = $events ?: [
            'order.created',
            'order.updated',
            'order.status.updated',
            'order.cancelled',
            'order.refunded',
            'customer.created',
            'customer.updated',
            'abandoned.cart',
            'transaction.updated',
        ];

        $registered = [];
        foreach ($targetEvents as $event) {
            try {
                $registered[] = $this->request($integration, 'POST', '/webhooks/subscribe', [
                    'name' => 'ThrobTech ' . $event,
                    'event' => $event,
                    'url' => $webhookUrl,
                    'version' => 2,
                ]);
            } catch (\Throwable $e) {
                $registered[] = ['event' => $event, 'error' => $e->getMessage()];
            }
        }

        return $registered;
    }

    public function deleteWebhooks(EcommerceIntegration $integration, array $webhookIds = []): bool
    {
        foreach ($webhookIds as $id) {
            try {
                $this->request($integration, 'DELETE', '/webhooks/unsubscribe', ['id' => $id]);
            } catch (\Throwable) {
                // Best-effort cleanup
            }
        }

        return true;
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        $secret = (string) config('services.salla.webhook_secret');
        if ($secret === '') {
            return false;
        }

        $normalizedHeaders = array_change_key_case($headers, CASE_LOWER);
        $sig = $normalizedHeaders['x-salla-signature'] ?? '';
        $signature = is_array($sig) ? (string) ($sig[0] ?? '') : (string) $sig;

        if ($signature === '') {
            return false;
        }

        $computed = hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($computed, $signature);
    }

    public function normalizeCustomer(array $raw): array
    {
        $first = trim((string) ($raw['first_name'] ?? ''));
        $last = trim((string) ($raw['last_name'] ?? ''));
        $fullName = trim((string) ($raw['full_name'] ?? $raw['name'] ?? "{$first} {$last}"));
        $mobileCode = (string) ($raw['mobile_code'] ?? '');
        $mobile = (string) ($raw['mobile'] ?? $raw['phone'] ?? '');
        $phone = $mobile !== '' && $mobileCode !== '' && !str_starts_with($mobile, '+') && !str_starts_with($mobile, ltrim($mobileCode, '+'))
            ? ltrim($mobileCode, '+') . ltrim($mobile, '0')
            : $mobile;

        return [
            'external_customer_id' => (string) ($raw['id'] ?? ''),
            'name' => $fullName !== '' ? $fullName : null,
            'email' => !empty($raw['email']) ? (string) $raw['email'] : null,
            'phone' => $phone !== '' ? $phone : null,
            'country' => $raw['country'] ?? ($raw['country_code'] ?? null),
            'city' => $raw['city'] ?? null,
            'orders_count' => (int) ($raw['orders_count'] ?? 0),
            'total_spent' => (float) ($raw['total_spent']['amount'] ?? $raw['total_spent'] ?? 0),
            'metadata' => $raw,
        ];
    }

    public function normalizeOrder(array $raw): array
    {
        $amounts = $raw['amounts'] ?? [];
        $statusRaw = is_array($raw['status'] ?? null)
            ? ($raw['status']['slug'] ?? $raw['status']['name'] ?? 'pending')
            : ($raw['status'] ?? 'pending');

        $paymentStatus = (string) ($raw['payment_status']
            ?? ($raw['payment_method_status'] ?? null)
            ?? (!empty($raw['is_paid']) ? 'paid' : 'pending'));

        $fulfillmentStatus = $raw['fulfillment_status']
            ?? (is_array($raw['shipping'] ?? null) ? ($raw['shipping']['status'] ?? null) : null);

        $items = [];
        foreach (($raw['items'] ?? []) as $item) {
            $unitPrice = (float) ($item['amounts']['price_without_tax']['amount']
                ?? $item['price']['amount']
                ?? $item['price']
                ?? 0);
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $totalPrice = (float) ($item['amounts']['total']['amount']
                ?? $item['total']['amount']
                ?? ($unitPrice * $qty));

            $items[] = [
                'external_product_id' => isset($item['product']['id']) ? (string) $item['product']['id'] : (isset($item['id']) ? (string) $item['id'] : null),
                'product_name' => (string) ($item['name'] ?? $item['product']['name'] ?? 'Product'),
                'sku' => $item['sku'] ?? ($item['product']['sku'] ?? null),
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'total_price' => $totalPrice,
                'metadata' => $item,
            ];
        }

        return [
            'external_order_id' => (string) ($raw['id'] ?? ''),
            'order_number' => (string) ($raw['reference_id'] ?? $raw['id'] ?? ''),
            'order_status' => strtolower((string) $statusRaw),
            'payment_status' => strtolower($paymentStatus),
            'fulfillment_status' => $fulfillmentStatus ? strtolower((string) $fulfillmentStatus) : null,
            'subtotal' => (float) ($amounts['sub_total']['amount'] ?? $raw['sub_total'] ?? 0),
            'discount' => (float) ($amounts['discounts'][0]['discount']['amount'] ?? $amounts['discount']['amount'] ?? 0),
            'shipping_amount' => (float) ($amounts['shipping_cost']['amount'] ?? 0),
            'tax_amount' => (float) ($amounts['tax']['amount']['amount'] ?? $amounts['tax']['amount'] ?? 0),
            'total_amount' => (float) ($amounts['total']['amount'] ?? $raw['total']['amount'] ?? $raw['total'] ?? 0),
            'currency' => (string) ($amounts['total']['currency'] ?? $raw['currency'] ?? 'SAR'),
            'order_date' => $raw['date']['date'] ?? $raw['created_at'] ?? now()->toDateTimeString(),
            'customer' => is_array($raw['customer'] ?? null) ? $this->normalizeCustomer($raw['customer']) : null,
            'items' => $items,
            'metadata' => $raw,
        ];
    }

    public function normalizePayment(array $raw): array
    {
        return [
            'external_payment_id' => (string) ($raw['id'] ?? $raw['transaction_id'] ?? ''),
            'external_order_id' => isset($raw['order_id']) ? (string) $raw['order_id'] : (isset($raw['order']['id']) ? (string) $raw['order']['id'] : null),
            'payment_method' => (string) ($raw['payment_method'] ?? $raw['method'] ?? 'unknown'),
            'payment_status' => strtolower((string) ($raw['status'] ?? 'pending')),
            'transaction_amount' => (float) ($raw['amount']['amount'] ?? $raw['amount'] ?? 0),
            'currency' => (string) ($raw['amount']['currency'] ?? $raw['currency'] ?? 'SAR'),
            'transaction_date' => $raw['created_at']['date'] ?? $raw['created_at'] ?? now()->toDateTimeString(),
            'metadata' => $raw,
        ];
    }

    public function normalizeAbandonedCart(array $raw): array
    {
        $customer = is_array($raw['customer'] ?? null) ? $this->normalizeCustomer($raw['customer']) : null;
        $items = [];
        foreach (($raw['items'] ?? []) as $item) {
            $items[] = [
                'external_product_id' => isset($item['product_id']) ? (string) $item['product_id'] : (isset($item['id']) ? (string) $item['id'] : null),
                'product_name' => (string) ($item['name'] ?? $item['product']['name'] ?? 'Item'),
                'sku' => $item['sku'] ?? null,
                'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                'unit_price' => (float) ($item['price']['amount'] ?? $item['price'] ?? 0),
                'metadata' => $item,
            ];
        }

        return [
            'external_cart_id' => (string) ($raw['id'] ?? ''),
            'customer' => $customer,
            'customer_email' => $customer['email'] ?? ($raw['customer_email'] ?? null),
            'customer_phone' => $customer['phone'] ?? ($raw['customer_mobile'] ?? null),
            'cart_total' => (float) ($raw['total']['amount'] ?? $raw['total'] ?? 0),
            'currency' => (string) ($raw['total']['currency'] ?? $raw['currency'] ?? 'SAR'),
            'recovery_url' => $raw['checkout_url'] ?? ($raw['recovery_url'] ?? null),
            'cart_status' => !empty($raw['recovered_at']) ? 'recovered' : 'abandoned',
            'abandoned_at' => $raw['created_at']['date'] ?? $raw['created_at'] ?? now()->toDateTimeString(),
            'recovered_at' => $raw['recovered_at'] ?? null,
            'items' => $items,
            'metadata' => $raw,
        ];
    }

    /**
     * Execute an authenticated Salla Admin v2 API call with atomic token refresh & rate-limit retry
     */
    protected function request(EcommerceIntegration $integration, string $method, string $path, array $params = [], int $attempt = 1): array
    {
        $this->ensureValidToken($integration);

        $baseUrl = rtrim((string) config('services.salla.api_base_url', 'https://api.salla.dev/admin/v2'), '/');
        $url = $baseUrl . '/' . ltrim($path, '/');

        $pending = Http::withToken((string) $integration->access_token)
            ->acceptJson()
            ->timeout(25);

        /** @var Response $response */
        $response = match (strtoupper($method)) {
            'GET' => $pending->get($url, $params),
            'POST' => $pending->post($url, $params),
            'PUT' => $pending->put($url, $params),
            'DELETE' => $pending->delete($url, $params),
            default => throw new RuntimeException("Unsupported HTTP method: {$method}"),
        };

        if ($response->status() === 401 && $attempt === 1 && !empty($integration->refresh_token)) {
            $this->refreshIntegrationToken($integration, true);
            return $this->request($integration, $method, $path, $params, 2);
        }

        if ($response->status() === 429 && $attempt <= 3) {
            $retryAfter = max(1, min(10, (int) ($response->header('Retry-After') ?? 2)));
            sleep($retryAfter);
            return $this->request($integration, $method, $path, $params, $attempt + 1);
        }

        if (!$response->successful()) {
            if ($response->status() === 401) {
                $integration->update(['connection_status' => EcommerceIntegration::STATUS_EXPIRED]);
            }
            $msg = $response->json('error.message') ?? $response->json('message') ?? "HTTP {$response->status()}";
            throw new RuntimeException("Salla API error ({$path}): {$msg}");
        }

        return $response->json() ?? [];
    }

    protected function ensureValidToken(EcommerceIntegration $integration): void
    {
        if (empty($integration->access_token)) {
            throw new RuntimeException('Salla store access token is missing or disconnected.');
        }

        if ($integration->token_expires_at && $integration->token_expires_at->subMinutes(5)->isPast()) {
            $this->refreshIntegrationToken($integration, false);
        }
    }

    protected function refreshIntegrationToken(EcommerceIntegration $integration, bool $force): void
    {
        Cache::lock("salla_token_refresh_{$integration->id}", 15)->block(10, function () use ($integration, $force) {
            $integration->refresh();
            if (!$force && $integration->token_expires_at && $integration->token_expires_at->subMinutes(5)->isFuture()) {
                return;
            }
            if (empty($integration->refresh_token)) {
                $integration->update(['connection_status' => EcommerceIntegration::STATUS_EXPIRED]);
                throw new RuntimeException('Salla refresh token missing; merchant must reconnect.');
            }

            $tokenData = $this->refreshAccessToken((string) $integration->refresh_token);
            $expiresIn = (int) ($tokenData['expires_in'] ?? 1209600);

            $integration->update([
                'access_token' => $tokenData['access_token'] ?? $integration->access_token,
                'refresh_token' => $tokenData['refresh_token'] ?? $integration->refresh_token,
                'token_expires_at' => now()->addSeconds($expiresIn),
                'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
            ]);
        });
    }
}

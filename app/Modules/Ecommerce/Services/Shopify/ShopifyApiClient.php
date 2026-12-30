<?php

namespace App\Modules\Ecommerce\Services\Shopify;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class ShopifyApiClient
{
    public function apiVersion(?EcommerceIntegration $integration = null): string
    {
        return (string) ($integration?->api_version ?: config('services.shopify.api_version', '2025-01'));
    }

    public function graphql(
        EcommerceIntegration $integration,
        string $query,
        array $variables = [],
        int $attempt = 1
    ): array {
        if (empty($integration->access_token) || empty($integration->store_domain)) {
            throw new RuntimeException('Shopify store credentials are missing or store is disconnected.');
        }

        $shop = $this->extractShopHost((string) $integration->store_domain);
        $version = $this->apiVersion($integration);
        $url = "https://{$shop}/admin/api/{$version}/graphql.json";

        /** @var Response $response */
        $response = Http::withHeaders([
            'X-Shopify-Access-Token' => (string) $integration->access_token,
            'Accept' => 'application/json',
        ])
            ->asJson()
            ->timeout(25)
            ->post($url, [
                'query' => $query,
                'variables' => (object) $variables,
            ]);

        if ($response->status() === 429 && $attempt <= 3) {
            $retryAfter = max(1, min(10, (int) ($response->header('Retry-After') ?? 2)));
            sleep($retryAfter);
            return $this->graphql($integration, $query, $variables, $attempt + 1);
        }

        if ($response->status() === 401) {
            $integration->update(['connection_status' => EcommerceIntegration::STATUS_EXPIRED]);
            Log::warning('[ShopifyApiClient] Unauthorized (401)', [
                'integration_id' => $integration->id,
                'shop' => $shop,
            ]);
            throw new RuntimeException('Shopify access token is invalid or revoked. Please reconnect your store.');
        }

        if (!$response->successful()) {
            $msg = $response->json('errors') ?? $response->body() ?: "HTTP {$response->status()}";
            Log::warning('[ShopifyApiClient] GraphQL HTTP error', [
                'integration_id' => $integration->id,
                'shop' => $shop,
                'status' => $response->status(),
                'error' => is_string($msg) ? substr($msg, 0, 300) : json_encode($msg),
            ]);
            throw new RuntimeException('Shopify GraphQL HTTP error: ' . (is_string($msg) ? $msg : json_encode($msg)));
        }

        $payload = $response->json() ?? [];
        $throttle = $payload['extensions']['cost']['throttleStatus'] ?? null;
        if (is_array($throttle)) {
            $currentlyAvailable = (float) ($throttle['currentlyAvailable'] ?? 1000);
            $restoreRate = max(1.0, (float) ($throttle['restoreRate'] ?? 50));
            if ($currentlyAvailable < 100) {
                $sleepSec = min(4, (int) ceil((100 - $currentlyAvailable) / $restoreRate));
                if ($sleepSec > 0) {
                    sleep($sleepSec);
                }
            }
        }

        $errors = $payload['errors'] ?? [];
        if (!empty($errors)) {
            $codes = array_map(fn ($e) => $e['extensions']['code'] ?? '', $errors);
            if (in_array('THROTTLED', $codes, true) && $attempt <= 3) {
                sleep(2);
                return $this->graphql($integration, $query, $variables, $attempt + 1);
            }

            $messages = array_map(fn ($e) => $e['message'] ?? 'GraphQL error', $errors);
            $joined = implode('; ', $messages);

            Log::warning('[ShopifyApiClient] GraphQL errors', [
                'integration_id' => $integration->id,
                'shop' => $shop,
                'codes' => $codes,
                'errors' => $joined,
            ]);

            if (in_array('ACCESS_DENIED', $codes, true)) {
                throw new RuntimeException("Shopify permission denied (protected data or missing scope): {$joined}");
            }

            throw new RuntimeException("Shopify GraphQL error: {$joined}");
        }

        return $payload['data'] ?? [];
    }

    public function extractShopHost(string $domain): string
    {
        $host = trim($domain);
        if (str_starts_with($host, 'http://') || str_starts_with($host, 'https://')) {
            $host = (string) parse_url($host, PHP_URL_HOST);
        }

        return strtolower(rtrim($host, '/'));
    }
}

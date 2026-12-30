<?php

namespace App\Modules\Ecommerce\Services\Zid;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

class ZidApiClient
{
    public function request(
        EcommerceIntegration $integration,
        string $method,
        string $path,
        array $params = [],
        array $options = [],
        int $attempt = 1
    ): array {
        $this->ensureValidTokens($integration);

        $storeId = (string) ($integration->store_id ?: '0');
        $rateKey = "zid_api_store:{$storeId}";
        if (RateLimiter::tooManyAttempts($rateKey, 60)) {
            $wait = max(1, min(5, RateLimiter::availableIn($rateKey)));
            if ($attempt <= 2) {
                sleep($wait);
                return $this->request($integration, $method, $path, $params, $options, $attempt + 1);
            }
            throw new RuntimeException('Zid API rate limit reached (60 req/min per store). Please retry shortly.');
        }
        RateLimiter::hit($rateKey, 60);

        $baseUrl = rtrim((string) config('services.zid.api_base_url', 'https://api.zid.sa'), '/');
        // Preserve exact path and trailing slash as passed
        $url = $baseUrl . '/' . ltrim($path, '/');

        $headers = [
            'Accept' => 'application/json',
            'Accept-Language' => $options['language'] ?? 'en',
            'X-Manager-Token' => (string) $integration->access_token,
        ];

        if (!empty($integration->authorization_token)) {
            $headers['Authorization'] = 'Bearer ' . (string) $integration->authorization_token;
        }

        if (!empty($integration->store_id) && ($options['include_store_id'] ?? true)) {
            $headers['Store-Id'] = (string) $integration->store_id;
        }

        if ($options['manager_role'] ?? true) {
            $headers['Role'] = 'Manager';
        }

        $pending = Http::withHeaders($headers)->timeout(25);

        /** @var Response $response */
        $response = match (strtoupper($method)) {
            'GET' => $pending->get($url, $params),
            'POST' => $pending->post($url, $params),
            'PUT' => $pending->put($url, $params),
            'PATCH' => $pending->patch($url, $params),
            'DELETE' => $pending->delete($url, $params),
            default => throw new RuntimeException("Unsupported HTTP method: {$method}"),
        };

        $isScopeError = $response->status() === 401
            && str_contains(strtolower((string) $response->body()), 'scope');

        if ($response->status() === 401 && !$isScopeError && $attempt === 1 && !empty($integration->refresh_token)) {
            $this->refreshIntegrationTokens($integration, true);
            return $this->request($integration, $method, $path, $params, $options, 2);
        }

        if ($response->status() === 429 && $attempt <= 3) {
            $retryAfter = max(1, min(10, (int) ($response->header('Retry-After') ?? 2)));
            sleep($retryAfter);
            return $this->request($integration, $method, $path, $params, $options, $attempt + 1);
        }

        if (!$response->successful()) {
            if ($response->status() === 401 && !$isScopeError) {
                $integration->update(['connection_status' => EcommerceIntegration::STATUS_EXPIRED]);
            }

            $message = $response->json('description')
                ?? $response->json('message')
                ?? $response->json('error_description')
                ?? $response->json('error')
                ?? "HTTP {$response->status()}";

            Log::warning('[ZidApiClient] API request failed', [
                'integration_id' => $integration->id,
                'store_id' => $integration->store_id,
                'method' => $method,
                'path' => $path,
                'status' => $response->status(),
                'error' => is_string($message) ? $message : json_encode($message),
            ]);

            $msgStr = is_string($message) ? $message : json_encode($message);
            throw new RuntimeException("Zid API error ({$path}): {$msgStr}");
        }

        return $response->json() ?? [];
    }

    public function refreshTokenPayload(string $refreshToken): array
    {
        $oauthUrl = rtrim((string) config('services.zid.oauth_url', 'https://oauth.zid.sa'), '/');

        $response = Http::acceptJson()
            ->asJson()
            ->timeout(20)
            ->post("{$oauthUrl}/oauth/token", [
                'grant_type' => 'refresh_token',
                'client_id' => config('services.zid.client_id'),
                'client_secret' => config('services.zid.client_secret'),
                'redirect_uri' => config('services.zid.redirect_uri'),
                'refresh_token' => $refreshToken,
            ]);

        if (!$response->successful()) {
            $err = $response->json('error_description') ?? $response->json('message') ?? "HTTP {$response->status()}";
            throw new RuntimeException("Zid token refresh failed: {$err}");
        }

        return $response->json() ?? [];
    }

    protected function ensureValidTokens(EcommerceIntegration $integration): void
    {
        if (empty($integration->access_token) || empty($integration->authorization_token)) {
            throw new RuntimeException('Zid store tokens are missing or store is disconnected.');
        }

        if ($integration->token_expires_at && $integration->token_expires_at->copy()->subMinutes(5)->isPast()) {
            $this->refreshIntegrationTokens($integration, false);
        }
    }

    protected function refreshIntegrationTokens(EcommerceIntegration $integration, bool $force): void
    {
        Cache::lock("zid_token_refresh_{$integration->id}", 15)->block(10, function () use ($integration, $force) {
            $integration->refresh();
            if (!$force && $integration->token_expires_at && $integration->token_expires_at->subMinutes(5)->isFuture()) {
                return;
            }
            if (empty($integration->refresh_token)) {
                $integration->update(['connection_status' => EcommerceIntegration::STATUS_EXPIRED]);
                throw new RuntimeException('Zid refresh token missing; merchant must reconnect.');
            }

            $tokenData = $this->refreshTokenPayload((string) $integration->refresh_token);
            $expiresIn = (int) ($tokenData['expires_in'] ?? 31536000);

            $integration->update([
                'access_token' => $tokenData['access_token'] ?? $integration->access_token,
                'authorization_token' => $tokenData['authorization'] ?? $integration->authorization_token,
                'refresh_token' => $tokenData['refresh_token'] ?? $integration->refresh_token,
                'token_expires_at' => now()->addSeconds($expiresIn),
                'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
            ]);
        });
    }
}

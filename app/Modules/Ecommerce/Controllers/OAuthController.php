<?php

namespace App\Modules\Ecommerce\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ecommerce\Jobs\SyncEcommerceIntegrationJob;
use App\Modules\Ecommerce\Services\SallaOAuthService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyOAuthService;
use App\Modules\Ecommerce\Services\Shopify\ShopifySyncService;
use App\Modules\Ecommerce\Services\Zid\ZidOAuthService;
use App\Modules\Ecommerce\Services\Zid\ZidSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class OAuthController extends Controller
{
    public function __construct(
        protected SallaOAuthService $sallaOAuth,
        protected ZidOAuthService $zidOAuth,
        protected ZidSyncService $zidSync,
        protected ShopifyOAuthService $shopifyOAuth,
        protected ShopifySyncService $shopifySync
    ) {}

    /**
     * Public App Market installation entry point (e.g. Zid Redirection / Installation URL).
     * Immediately sends the merchant on to the provider's OAuth authorization page.
     */
    public function install(Request $request, string $provider): RedirectResponse
    {
        $key = strtolower($provider);
        $frontendUrl = rtrim((string) config("services.{$key}.frontend_url", config('services.salla.frontend_url', 'https://crm.throbtech.com')), '/');

        if ($key === 'zid') {
            try {
                return redirect()->away($this->zidOAuth->createMarketplaceInstallUrl());
            } catch (Throwable $e) {
                return redirect("{$frontendUrl}/integrations/ecommerce/stores?error=" . urlencode($e->getMessage()));
            }
        }

        return redirect("{$frontendUrl}/integrations/ecommerce/stores");
    }

    public function connect(Request $request, string $provider): JsonResponse
    {
        $key = strtolower($provider);
        if (!in_array($key, ['salla', 'zid', 'shopify'], true)) {
            return response()->json(['success' => false, 'message' => 'Unsupported e-commerce provider.'], 422);
        }

        try {
            $tenantId = (int) $request->user()->tenant_id;
            $userId = (int) $request->user()->id;

            $url = match ($key) {
                'zid' => $this->zidOAuth->createAuthorizationUrl($tenantId, $userId),
                'shopify' => $this->shopifyOAuth->createAuthorizationUrl($tenantId, $userId, (string) $request->input('shop', '')),
                default => $this->sallaOAuth->createAuthorizationUrl($tenantId, $userId),
            };

            return response()->json([
                'success' => true,
                'authorization_url' => $url,
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $key = strtolower($provider);
        $frontendUrl = rtrim((string) config("services.{$key}.frontend_url", config('services.salla.frontend_url', 'http://localhost:3000')), '/');

        if (!in_array($key, ['salla', 'zid', 'shopify'], true)) {
            return redirect("{$frontendUrl}/integrations/ecommerce/stores?error=" . urlencode('Unsupported provider'));
        }

        if ($request->filled('error')) {
            $err = (string) ($request->input('error_description') ?: $request->input('error'));
            return redirect("{$frontendUrl}/integrations/ecommerce/stores?error=" . urlencode($err));
        }

        $code = (string) $request->input('code', '');
        $state = (string) $request->input('state', '');

        if ($code === '' || $state === '') {
            Log::warning('[EcommerceOAuth] Callback missing required parameters', [
                'provider' => $key,
                'has_code' => $code !== '',
                'has_state' => $state !== '',
                'query_keys' => array_keys($request->query()),
            ]);

            $msg = $code === '' && $state === ''
                ? 'Missing authorization code and state.'
                : ($code === '' ? 'Missing authorization code.' : 'Missing OAuth state parameter.');

            return redirect("{$frontendUrl}/integrations/ecommerce/stores?error=" . urlencode($msg));
        }

        try {
            if ($key === 'zid') {
                $integration = $this->zidOAuth->handleCallback($code, $state);
                try {
                    $this->zidSync->setupWebhooks($integration, url('/api/v1/ecommerce/webhooks/zid'));
                } catch (Throwable) {
                    // Non-fatal during OAuth callback; merchant can re-register from Settings
                }
            } elseif ($key === 'shopify') {
                $integration = $this->shopifyOAuth->handleCallback($request->query());
                try {
                    $this->shopifySync->setupWebhooks($integration, url('/api/v1/ecommerce/webhooks/shopify'));
                } catch (Throwable) {
                    // Non-fatal during OAuth callback
                }
            } else {
                $integration = $this->sallaOAuth->handleCallback($code, $state);
            }

            SyncEcommerceIntegrationJob::dispatch($integration->id, 'all', 'initial');

            return redirect("{$frontendUrl}/integrations/ecommerce/stores?connected=1&provider={$key}&store_id=" . urlencode((string) $integration->id));
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (str_starts_with($msg, 'PENDING_ZID_INSTALL:')) {
                $installToken = substr($msg, strlen('PENDING_ZID_INSTALL:'));
                return redirect("{$frontendUrl}/integrations/ecommerce/stores?connected=1&provider=zid&zid_install=" . urlencode($installToken));
            }
            return redirect("{$frontendUrl}/integrations/ecommerce/stores?error=" . urlencode($msg));
        }
    }
}

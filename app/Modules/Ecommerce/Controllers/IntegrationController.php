<?php

namespace App\Modules\Ecommerce\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ecommerce\Models\EcommerceAbandonedCart;
use App\Modules\Ecommerce\Models\EcommerceCustomer;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceOrder;
use App\Modules\Ecommerce\Models\EcommercePayment;
use App\Modules\Ecommerce\Models\EcommerceSyncLog;
use App\Modules\Ecommerce\Services\AddonEntitlementService;
use App\Modules\Ecommerce\Services\EcommerceProviderManager;
use App\Modules\Ecommerce\Services\SallaOAuthService;
use App\Modules\Ecommerce\Services\Zid\ZidOAuthService;
use App\Modules\Ecommerce\Services\Zid\ZidSyncService;
use App\Services\PhaseOne\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class IntegrationController extends Controller
{
    public function __construct(
        protected EcommerceProviderManager $providers,
        protected SallaOAuthService $oauth,
        protected ZidOAuthService $zidOAuth,
        protected ZidSyncService $zidSync,
        protected AddonEntitlementService $entitlements
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $subscription = $this->entitlements->getSubscription($tenantId);
        $stores = EcommerceIntegration::forTenant($tenantId)->latest()->get();

        return response()->json([
            'success' => true,
            'data' => [
                'addon' => [
                    'active' => $subscription ? $subscription->isActive() : false,
                    'status' => $subscription?->status ?? 'inactive',
                    'store_limit' => $subscription?->store_limit ?? 0,
                    'price' => $subscription?->price ?? 0,
                    'currency' => $subscription?->currency ?? 'SAR',
                    'billing_cycle' => $subscription?->billing_cycle ?? 'monthly',
                ],
                'metrics' => [
                    'connected_stores' => $stores->where('connection_status', EcommerceIntegration::STATUS_CONNECTED)->count(),
                    'total_customers' => EcommerceCustomer::forTenant($tenantId)->count(),
                    'total_orders' => EcommerceOrder::forTenant($tenantId)->count(),
                    'paid_orders' => EcommerceOrder::forTenant($tenantId)->where('payment_status', 'paid')->count(),
                    'total_revenue' => (float) EcommerceOrder::forTenant($tenantId)->where('payment_status', 'paid')->sum('total_amount'),
                    'total_payments' => EcommercePayment::forTenant($tenantId)->count(),
                    'abandoned_carts' => EcommerceAbandonedCart::forTenant($tenantId)->where('cart_status', EcommerceAbandonedCart::STATUS_ABANDONED)->count(),
                    'recovered_carts' => EcommerceAbandonedCart::forTenant($tenantId)->where('cart_status', EcommerceAbandonedCart::STATUS_RECOVERED)->count(),
                    'failed_syncs' => EcommerceSyncLog::forTenant($tenantId)->where('status', EcommerceSyncLog::STATUS_FAILED)->count(),
                ],
                'stores' => $stores,
                'marketplace' => $this->providers->marketplace(),
            ],
        ]);
    }

    public function marketplace(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $stores = EcommerceIntegration::forTenant($tenantId)->get();

        return response()->json([
            'success' => true,
            'data' => [
                'providers' => $this->providers->marketplace(),
                'stores' => $stores,
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $stores = EcommerceIntegration::forTenant($tenantId)->latest()->get();

        return response()->json([
            'success' => true,
            'data' => $stores,
        ]);
    }

    public function updateSettings(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $integration = EcommerceIntegration::forTenant($tenantId)->findOrFail($id);

        $validated = $request->validate([
            'auto_sync' => ['nullable', 'boolean'],
            'abandoned_cart_auto_recovery' => ['nullable', 'boolean'],
            'abandoned_cart_template_id' => ['nullable', 'integer'],
        ]);

        $integration->update([
            'settings' => array_merge($integration->settings ?? [], $validated),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Store settings updated.',
            'data' => $integration->fresh(),
        ]);
    }

    public function registerWebhooks(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $integration = EcommerceIntegration::forTenant($tenantId)->findOrFail($id);

        try {
            $webhookPath = match ($integration->provider) {
                'zid' => '/api/v1/ecommerce/webhooks/zid',
                'shopify' => '/api/v1/ecommerce/webhooks/shopify',
                default => '/api/webhooks/ecommerce/' . $integration->provider,
            };
            $webhookUrl = url($webhookPath);
            $result = $this->providers->driver($integration->provider)->registerWebhooks($integration, $webhookUrl);

            $integration->update([
                'settings' => array_merge($integration->settings ?? [], [
                    'webhooks_registered_at' => now()->toIso8601String(),
                    'webhook_url' => $webhookUrl,
                ]),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Webhooks registration requested.',
                'data' => $result,
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function webhookHealth(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $integration = EcommerceIntegration::forTenant($tenantId)->findOrFail($id);

        if ($integration->provider !== 'zid') {
            return response()->json(['success' => true, 'data' => ['healthy' => true, 'broken_count' => 0, 'broken_webhooks' => []]]);
        }

        try {
            return response()->json(['success' => true, 'data' => $this->zidSync->checkHealth($integration)]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function recoverWebhooks(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $integration = EcommerceIntegration::forTenant($tenantId)->findOrFail($id);

        if ($integration->provider !== 'zid') {
            return response()->json(['success' => false, 'message' => 'Webhook recovery is only applicable to Zid stores.'], 422);
        }

        try {
            $result = $this->zidSync->recoverBroken($integration);
            return response()->json(['success' => true, 'message' => 'Broken webhooks recovery triggered.', 'data' => $result]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function disconnect(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $integration = EcommerceIntegration::forTenant($tenantId)->findOrFail($id);

        if ($integration->provider === 'zid') {
            $this->zidOAuth->disconnect($integration);
        } else {
            $this->oauth->disconnect($integration);
        }
        app(AuditService::class)->record($tenantId, 'ecommerce', 'disconnect', $integration, [], ['connection_status' => 'disconnected']);

        return response()->json([
            'success' => true,
            'message' => 'Store disconnected successfully.',
        ]);
    }
}

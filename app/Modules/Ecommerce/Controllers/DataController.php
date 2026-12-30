<?php

namespace App\Modules\Ecommerce\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ecommerce\Jobs\AbandonedCartRecoveryJob;
use App\Modules\Ecommerce\Jobs\ProcessEcommerceWebhookJob;
use App\Modules\Ecommerce\Jobs\SyncEcommerceIntegrationJob;
use App\Modules\Ecommerce\Models\EcommerceAbandonedCart;
use App\Modules\Ecommerce\Models\EcommerceCustomer;
use App\Modules\Ecommerce\Models\EcommerceFulfillment;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceOrder;
use App\Modules\Ecommerce\Models\EcommercePayment;
use App\Modules\Ecommerce\Models\EcommerceProduct;
use App\Modules\Ecommerce\Models\EcommerceSyncLog;
use App\Modules\Ecommerce\Models\EcommerceWebhookLog;
use App\Modules\Ecommerce\Services\AddonEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DataController extends Controller
{
    public function __construct(
        protected AddonEntitlementService $entitlements
    ) {}

    public function customers(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $query = EcommerceCustomer::forTenant($tenantId)
            ->with(['integration:id,store_name,provider', 'contact:id,name,phone,email']);

        if ($request->filled('integration_id')) {
            $query->where('integration_id', (int) $request->input('integration_id'));
        }
        if ($request->filled('provider')) {
            $prov = (string) $request->input('provider');
            $query->whereHas('integration', fn($iq) => $iq->where('provider', $prov));
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->input('search'));
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                  ->orWhere('email', 'like', "%{$s}%")
                  ->orWhere('phone', 'like', "%{$s}%")
                  ->orWhere('external_customer_id', 'like', "%{$s}%");
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest()->paginate((int) $request->input('per_page', 20)),
        ]);
    }

    public function customerShow(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $customer = EcommerceCustomer::forTenant($tenantId)
            ->with(['integration:id,store_name,provider', 'contact', 'orders' => fn($q) => $q->latest('order_date')->limit(20)])
            ->findOrFail($id);

        return response()->json(['success' => true, 'data' => $customer]);
    }

    public function orders(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $query = EcommerceOrder::forTenant($tenantId)
            ->with(['integration:id,store_name,provider', 'customer:id,name,email,phone', 'items']);

        if ($request->filled('integration_id')) {
            $query->where('integration_id', (int) $request->input('integration_id'));
        }
        if ($request->filled('provider')) {
            $prov = (string) $request->input('provider');
            $query->whereHas('integration', fn($iq) => $iq->where('provider', $prov));
        }
        if ($request->filled('order_status')) {
            $query->where('order_status', (string) $request->input('order_status'));
        }
        if ($request->filled('payment_status')) {
            $query->where('payment_status', (string) $request->input('payment_status'));
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->input('search'));
            $query->where(function ($q) use ($s) {
                $q->where('order_number', 'like', "%{$s}%")
                  ->orWhere('external_order_id', 'like', "%{$s}%")
                  ->orWhereHas('customer', fn($cq) => $cq->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"));
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest('order_date')->paginate((int) $request->input('per_page', 20)),
        ]);
    }

    public function orderShow(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $order = EcommerceOrder::forTenant($tenantId)
            ->with(['integration:id,store_name,provider', 'customer', 'items', 'payments'])
            ->findOrFail($id);

        return response()->json(['success' => true, 'data' => $order]);
    }

    public function payments(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $query = EcommercePayment::forTenant($tenantId)
            ->with(['integration:id,store_name,provider', 'order:id,order_number,total_amount']);

        if ($request->filled('integration_id')) {
            $query->where('integration_id', (int) $request->input('integration_id'));
        }
        if ($request->filled('provider')) {
            $prov = (string) $request->input('provider');
            $query->whereHas('integration', fn($iq) => $iq->where('provider', $prov));
        }
        if ($request->filled('payment_status')) {
            $query->where('payment_status', (string) $request->input('payment_status'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest('transaction_date')->paginate((int) $request->input('per_page', 20)),
        ]);
    }

    public function abandonedCarts(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $query = EcommerceAbandonedCart::forTenant($tenantId)
            ->with(['integration:id,store_name,provider', 'customer:id,name,email,phone', 'items']);

        if ($request->filled('integration_id')) {
            $query->where('integration_id', (int) $request->input('integration_id'));
        }
        if ($request->filled('provider')) {
            $prov = (string) $request->input('provider');
            $query->whereHas('integration', fn($iq) => $iq->where('provider', $prov));
        }
        if ($request->filled('cart_status')) {
            $query->where('cart_status', (string) $request->input('cart_status'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest('abandoned_at')->paginate((int) $request->input('per_page', 20)),
        ]);
    }

    public function products(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $query = EcommerceProduct::forTenant($tenantId)->with('integration:id,store_name,provider');

        if ($request->filled('integration_id')) {
            $query->where('integration_id', (int) $request->input('integration_id'));
        }
        if ($request->filled('provider')) {
            $prov = (string) $request->input('provider');
            $query->whereHas('integration', fn ($iq) => $iq->where('provider', $prov));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->input('search'));
            $query->where(function ($q) use ($s) {
                $q->where('title', 'like', "%{$s}%")
                    ->orWhere('handle', 'like', "%{$s}%")
                    ->orWhere('external_product_id', 'like', "%{$s}%");
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest('product_updated_at')->paginate((int) $request->input('per_page', 25)),
        ]);
    }

    public function fulfillments(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $query = EcommerceFulfillment::forTenant($tenantId)
            ->with(['integration:id,store_name,provider', 'order:id,order_number']);

        if ($request->filled('integration_id')) {
            $query->where('integration_id', (int) $request->input('integration_id'));
        }
        if ($request->filled('provider')) {
            $prov = (string) $request->input('provider');
            $query->whereHas('integration', fn ($iq) => $iq->where('provider', $prov));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->input('search'));
            $query->where(function ($q) use ($s) {
                $q->where('tracking_number', 'like', "%{$s}%")
                    ->orWhere('shipping_company', 'like', "%{$s}%")
                    ->orWhere('external_order_id', 'like', "%{$s}%");
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest('fulfilled_at')->paginate((int) $request->input('per_page', 25)),
        ]);
    }

    public function triggerCartRecovery(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $cart = EcommerceAbandonedCart::forTenant($tenantId)->findOrFail($id);

        AbandonedCartRecoveryJob::dispatch($cart->id);

        return response()->json([
            'success' => true,
            'message' => 'Abandoned cart recovery job queued.',
        ]);
    }

    public function triggerSync(Request $request, int $integrationId): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        if (!$this->entitlements->isActive($tenantId)) {
            return response()->json(['success' => false, 'message' => 'E-commerce Integration add-on is not active.'], 403);
        }

        $integration = EcommerceIntegration::forTenant($tenantId)->findOrFail($integrationId);
        $entity = (string) $request->input('entity_type', 'all');

        SyncEcommerceIntegrationJob::dispatchSync($integration->id, $entity, 'manual');

        $latestLogs = EcommerceSyncLog::forTenant($tenantId)
            ->where('integration_id', $integration->id)
            ->latest('id')
            ->limit(4)
            ->get();

        $failed = $latestLogs->firstWhere('status', EcommerceSyncLog::STATUS_FAILED);

        return response()->json([
            'success' => $failed === null,
            'message' => $failed
                ? 'Sync completed with errors: ' . ($failed->error_message ?: 'Check Sync History.')
                : 'Synchronization completed.',
            'data' => $latestLogs,
        ]);
    }

    public function syncLogs(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $logs = EcommerceSyncLog::forTenant($tenantId)
            ->with('integration:id,store_name,provider')
            ->latest()
            ->paginate((int) $request->input('per_page', 25));

        return response()->json(['success' => true, 'data' => $logs]);
    }

    public function webhookLogs(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $logs = EcommerceWebhookLog::forTenant($tenantId)
            ->with('integration:id,store_name,provider')
            ->latest()
            ->paginate((int) $request->input('per_page', 25));

        return response()->json(['success' => true, 'data' => $logs]);
    }

    public function retryWebhook(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $log = EcommerceWebhookLog::forTenant($tenantId)->findOrFail($id);

        $log->update(['processing_status' => EcommerceWebhookLog::STATUS_PENDING, 'error_message' => null]);
        ProcessEcommerceWebhookJob::dispatch($log->id);

        return response()->json(['success' => true, 'message' => 'Webhook queued for retry.']);
    }
}

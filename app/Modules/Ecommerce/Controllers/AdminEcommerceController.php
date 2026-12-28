<?php

namespace App\Modules\Ecommerce\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ecommerce\Jobs\SyncEcommerceIntegrationJob;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceSyncLog;
use App\Modules\Ecommerce\Models\EcommerceWebhookLog;
use App\Modules\Ecommerce\Models\TenantAddonSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminEcommerceController extends Controller
{
    public function overview(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'total_integrations' => EcommerceIntegration::count(),
                'connected_integrations' => EcommerceIntegration::where('connection_status', EcommerceIntegration::STATUS_CONNECTED)->count(),
                'failed_syncs_24h' => EcommerceSyncLog::where('status', EcommerceSyncLog::STATUS_FAILED)->where('created_at', '>=', now()->subDay())->count(),
                'failed_webhooks_24h' => EcommerceWebhookLog::where('processing_status', EcommerceWebhookLog::STATUS_FAILED)->where('created_at', '>=', now()->subDay())->count(),
                'active_addons' => TenantAddonSubscription::where('addon_key', TenantAddonSubscription::ADDON_ECOMMERCE)->where('status', TenantAddonSubscription::STATUS_ACTIVE)->count(),
            ],
        ]);
    }

    public function integrations(Request $request): JsonResponse
    {
        $integrations = EcommerceIntegration::with('tenant:id,name')
            ->latest()
            ->paginate((int) $request->input('per_page', 25));

        return response()->json(['success' => true, 'data' => $integrations]);
    }

    public function syncLogs(Request $request): JsonResponse
    {
        $logs = EcommerceSyncLog::with(['tenant:id,name', 'integration:id,store_name,provider'])
            ->latest()
            ->paginate((int) $request->input('per_page', 30));

        return response()->json(['success' => true, 'data' => $logs]);
    }

    public function webhookLogs(Request $request): JsonResponse
    {
        $logs = EcommerceWebhookLog::with(['tenant:id,name', 'integration:id,store_name,provider'])
            ->latest()
            ->paginate((int) $request->input('per_page', 30));

        return response()->json(['success' => true, 'data' => $logs]);
    }

    public function retrySync(int $integrationId): JsonResponse
    {
        $integration = EcommerceIntegration::findOrFail($integrationId);
        SyncEcommerceIntegrationJob::dispatch($integration->id, 'all', 'admin_retry');

        return response()->json(['success' => true, 'message' => 'Admin retry sync queued.']);
    }

    public function suspendIntegration(int $integrationId): JsonResponse
    {
        $integration = EcommerceIntegration::findOrFail($integrationId);
        $integration->update(['connection_status' => EcommerceIntegration::STATUS_SUSPENDED]);

        return response()->json(['success' => true, 'message' => 'Integration suspended.']);
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $subs = TenantAddonSubscription::with('tenant:id,name')
            ->where('addon_key', TenantAddonSubscription::ADDON_ECOMMERCE)
            ->latest()
            ->paginate((int) $request->input('per_page', 25));

        return response()->json(['success' => true, 'data' => $subs]);
    }

    public function updateSubscription(Request $request, int $tenantId): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:active,inactive,suspended'],
            'store_limit' => ['required', 'integer', 'min:1', 'max:100'],
            'price' => ['required', 'numeric', 'min:0'],
            'billing_cycle' => ['required', 'string', 'in:monthly,yearly'],
        ]);

        $sub = TenantAddonSubscription::updateOrCreate(
            ['tenant_id' => $tenantId, 'addon_key' => TenantAddonSubscription::ADDON_ECOMMERCE],
            array_merge($validated, [
                'currency' => 'SAR',
                'activated_at' => $validated['status'] === 'active' ? now() : null,
            ])
        );

        return response()->json(['success' => true, 'message' => 'Add-on subscription updated.', 'data' => $sub]);
    }
}

<?php

namespace App\Modules\Ecommerce\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ecommerce\Services\AddonEntitlementService;
use App\Services\PhaseOne\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AddonController extends Controller
{
    public function __construct(
        protected AddonEntitlementService $entitlements
    ) {}

    public function status(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $sub = $this->entitlements->getSubscription($tenantId);

        return response()->json([
            'success' => true,
            'data' => $sub ?: [
                'addon_key' => 'ecommerce_integration',
                'status' => 'inactive',
                'store_limit' => 0,
                'price' => 0,
                'currency' => 'SAR',
                'billing_cycle' => 'monthly',
            ],
        ]);
    }

    public function activate(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $validated = $request->validate([
            'store_limit' => ['nullable', 'integer', 'min:1', 'max:25'],
            'billing_cycle' => ['nullable', 'string', 'in:monthly,yearly'],
        ]);

        $existing = $this->entitlements->getSubscription($tenantId);
        $sub = $this->entitlements->activateAddon(
            $tenantId,
            (int) ($validated['store_limit'] ?? $existing?->store_limit ?? 1),
            (float) ($existing?->price ?? 0),
            (string) ($validated['billing_cycle'] ?? $existing?->billing_cycle ?? 'monthly')
        );

        app(AuditService::class)->record($tenantId, 'ecommerce_addon', 'activate', $sub);

        return response()->json([
            'success' => true,
            'message' => 'E-commerce Integration add-on activated.',
            'data' => $sub,
        ]);
    }

    public function deactivate(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $sub = $this->entitlements->deactivateAddon($tenantId);

        if ($sub) {
            app(AuditService::class)->record($tenantId, 'ecommerce_addon', 'deactivate', $sub);
        }

        return response()->json([
            'success' => true,
            'message' => 'E-commerce Integration add-on deactivated.',
            'data' => $sub,
        ]);
    }
}

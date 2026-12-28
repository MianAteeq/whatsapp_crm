<?php

namespace App\Modules\Ecommerce\Services;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\TenantAddonSubscription;
use RuntimeException;

class AddonEntitlementService
{
    public function getSubscription(int $tenantId): ?TenantAddonSubscription
    {
        return TenantAddonSubscription::forTenant($tenantId)
            ->where('addon_key', TenantAddonSubscription::ADDON_ECOMMERCE)
            ->first();
    }

    public function isActive(int $tenantId): bool
    {
        $sub = $this->getSubscription($tenantId);
        return $sub ? $sub->isActive() : false;
    }

    public function assertCanConnectStore(int $tenantId, string $provider, ?string $reconnectingStoreId = null): void
    {
        $sub = $this->getSubscription($tenantId);
        if (!$sub || !$sub->isActive()) {
            throw new RuntimeException('The E-commerce Integration add-on is not active for this workspace. Please activate it in Billing / E-commerce Settings.');
        }

        $connectedQuery = EcommerceIntegration::forTenant($tenantId)
            ->where('connection_status', EcommerceIntegration::STATUS_CONNECTED);

        if ($reconnectingStoreId) {
            $connectedQuery->where(function ($q) use ($provider, $reconnectingStoreId) {
                $q->where('provider', '!=', $provider)
                  ->orWhere('store_id', '!=', $reconnectingStoreId);
            });
        }

        if ($connectedQuery->count() >= max(1, (int) $sub->store_limit)) {
            throw new RuntimeException("Store connection limit reached ({$sub->store_limit}). Upgrade your E-commerce Integration add-on to connect more stores.");
        }
    }

    public function activateAddon(int $tenantId, int $storeLimit = 1, float $price = 0, string $billingCycle = 'monthly'): TenantAddonSubscription
    {
        return TenantAddonSubscription::updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'addon_key' => TenantAddonSubscription::ADDON_ECOMMERCE,
            ],
            [
                'status' => TenantAddonSubscription::STATUS_ACTIVE,
                'store_limit' => max(1, $storeLimit),
                'price' => $price,
                'currency' => 'SAR',
                'billing_cycle' => $billingCycle,
                'activated_at' => now(),
                'expires_at' => null,
            ]
        );
    }

    public function deactivateAddon(int $tenantId): ?TenantAddonSubscription
    {
        $sub = $this->getSubscription($tenantId);
        if ($sub) {
            $sub->update(['status' => TenantAddonSubscription::STATUS_INACTIVE]);
        }

        return $sub;
    }
}

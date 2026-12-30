<?php

namespace App\Modules\Ecommerce\Jobs;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Services\AbandonedCartSyncService;
use App\Modules\Ecommerce\Services\CustomerSyncService;
use App\Modules\Ecommerce\Services\OrderSyncService;
use App\Modules\Ecommerce\Services\PaymentSyncService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyFulfillmentService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyProductService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncEcommerceIntegrationJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [30, 120, 300];
    public int $uniqueFor = 600;

    public function __construct(
        public int $integrationId,
        public string $entityType = 'all',
        public string $syncType = 'manual'
    ) {}

    public function uniqueId(): string
    {
        return "ecommerce_sync:{$this->integrationId}:{$this->entityType}";
    }

    public function handle(
        CustomerSyncService $customerSync,
        OrderSyncService $orderSync,
        PaymentSyncService $paymentSync,
        AbandonedCartSyncService $cartSync,
        ShopifyProductService $shopifyProducts,
        ShopifyFulfillmentService $shopifyFulfillments
    ): void {
        $integration = EcommerceIntegration::find($this->integrationId);
        if (!$integration || $integration->connection_status !== EcommerceIntegration::STATUS_CONNECTED) {
            return;
        }

        if (in_array($this->entityType, ['all', 'customers'], true)) {
            $customerSync->syncAll($integration, $this->syncType);
        }
        if (in_array($this->entityType, ['all', 'orders'], true)) {
            $orderSync->syncAll($integration, $this->syncType);
        }
        if (in_array($this->entityType, ['all', 'payments'], true)) {
            $paymentSync->syncAll($integration, $this->syncType);
        }
        if (in_array($this->entityType, ['all', 'abandoned_carts'], true)) {
            $cartSync->syncAll($integration, $this->syncType);
        }
        if ($integration->provider === 'shopify' && in_array($this->entityType, ['all', 'products'], true)) {
            $shopifyProducts->sync($integration);
        }
        if ($integration->provider === 'shopify' && in_array($this->entityType, ['all', 'fulfillments'], true)) {
            $shopifyFulfillments->syncFromOrders($integration);
        }

        $integration->update(['last_synced_at' => now()]);
    }
}

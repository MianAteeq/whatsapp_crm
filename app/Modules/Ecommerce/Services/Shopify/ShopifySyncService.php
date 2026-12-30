<?php

namespace App\Modules\Ecommerce\Services\Shopify;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Services\AbandonedCartSyncService;
use App\Modules\Ecommerce\Services\CustomerSyncService;
use App\Modules\Ecommerce\Services\OrderSyncService;
use App\Modules\Ecommerce\Services\PaymentSyncService;

class ShopifySyncService
{
    public function __construct(
        protected CustomerSyncService $customers,
        protected OrderSyncService $orders,
        protected PaymentSyncService $payments,
        protected AbandonedCartSyncService $carts,
        protected ShopifyProductService $products,
        protected ShopifyFulfillmentService $fulfillments,
        protected ShopifyWebhookService $webhooks
    ) {}

    public function syncAll(EcommerceIntegration $integration, string $syncType = 'manual'): array
    {
        return [
            'customers' => $this->customers->sync($integration, $syncType),
            'orders' => $this->orders->sync($integration, $syncType),
            'payments' => $this->payments->sync($integration, $syncType),
            'abandoned_carts' => $this->carts->sync($integration, $syncType),
            'products' => $this->products->sync($integration),
            'fulfillments' => $this->fulfillments->syncFromOrders($integration),
        ];
    }

    public function setupWebhooks(EcommerceIntegration $integration, string $webhookUrl): array
    {
        return $this->webhooks->registerStoreWebhooks($integration, $webhookUrl);
    }
}

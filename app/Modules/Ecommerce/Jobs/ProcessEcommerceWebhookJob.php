<?php

namespace App\Modules\Ecommerce\Jobs;

use App\Modules\Ecommerce\Models\EcommerceCustomer;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceProduct;
use App\Modules\Ecommerce\Models\EcommerceWebhookLog;
use App\Modules\Ecommerce\Services\AbandonedCartSyncService;
use App\Modules\Ecommerce\Services\CustomerSyncService;
use App\Modules\Ecommerce\Services\EcommerceProviderManager;
use App\Modules\Ecommerce\Services\OrderSyncService;
use App\Modules\Ecommerce\Services\PaymentSyncService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyFulfillmentService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyNormalizer;
use App\Modules\Ecommerce\Services\Shopify\ShopifyProductService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessEcommerceWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [15, 60, 180];

    public function __construct(public int $webhookLogId) {}

    public function handle(
        EcommerceProviderManager $providers,
        CustomerSyncService $customerSync,
        OrderSyncService $orderSync,
        PaymentSyncService $paymentSync,
        AbandonedCartSyncService $cartSync,
        ShopifyProductService $shopifyProducts,
        ShopifyFulfillmentService $shopifyFulfillments,
        ShopifyNormalizer $shopifyNormalizer
    ): void {
        $log = EcommerceWebhookLog::find($this->webhookLogId);
        if (!$log || !$log->signature_valid || $log->processing_status === EcommerceWebhookLog::STATUS_PROCESSED) {
            return;
        }

        $payload = $log->payload ?? [];
        $event = strtolower((string) ($log->event_name ?: ($payload['event'] ?? '')));
        $merchantId = (string) ($payload['merchant'] ?? $payload['store_id'] ?? '');

        $integration = $log->integration_id
            ? EcommerceIntegration::find($log->integration_id)
            : EcommerceIntegration::where('provider', $log->provider)
                ->where('store_id', $merchantId)
                ->first();

        if (!$integration) {
            $log->update([
                'processing_status' => EcommerceWebhookLog::STATUS_IGNORED,
                'error_message' => "No matching integration found for store [{$merchantId}].",
                'processed_at' => now(),
            ]);
            return;
        }

        if (!$log->tenant_id || !$log->integration_id) {
            $log->update([
                'tenant_id' => $integration->tenant_id,
                'integration_id' => $integration->id,
            ]);
        }

        try {
            $driver = $providers->driver($integration->provider);
            $data = $payload['data'] ?? $payload;

            if (str_starts_with($event, 'order.payment_status.') || $event === 'order.refund.create') {
                $normalizedOrder = $driver->normalizeOrder($data);
                if (!empty($normalizedOrder['external_order_id'])) {
                    $orderSync->upsertNormalized($integration, $normalizedOrder);
                }
                $normalizedPayment = $driver->normalizePayment($data);
                if (!empty($normalizedPayment['external_payment_id'])) {
                    $paymentSync->upsertNormalized($integration, $normalizedPayment);
                }
            } elseif (str_starts_with($event, 'order.') || str_starts_with($event, 'orders/') || $event === 'refunds/create') {
                $normalized = $driver->normalizeOrder($data);
                if (!empty($normalized['external_order_id'])) {
                    $orderSync->upsertNormalized($integration, $normalized);
                }
                if ($event === 'orders/paid' || $event === 'refunds/create') {
                    $normalizedPayment = $driver->normalizePayment($data);
                    if (!empty($normalizedPayment['external_payment_id'])) {
                        $paymentSync->upsertNormalized($integration, $normalizedPayment);
                    }
                }
            } elseif ($event === 'customers/delete') {
                $extId = (string) ($data['id'] ?? '');
                if ($extId !== '') {
                    EcommerceCustomer::where('integration_id', $integration->id)
                        ->where('external_customer_id', $extId)
                        ->delete();
                }
            } elseif (str_starts_with($event, 'customer.') || str_starts_with($event, 'customers/')) {
                $normalized = $driver->normalizeCustomer($data);
                if (!empty($normalized['external_customer_id'])) {
                    $customerSync->upsertNormalized($integration, $normalized);
                }
            } elseif ($event === 'products/delete') {
                $extId = (string) ($data['id'] ?? '');
                if ($extId !== '') {
                    EcommerceProduct::where('integration_id', $integration->id)
                        ->where('external_product_id', $extId)
                        ->delete();
                }
            } elseif (str_starts_with($event, 'products/')) {
                $normalized = $shopifyNormalizer->normalizeProduct($data);
                if (!empty($normalized['external_product_id'])) {
                    $shopifyProducts->upsertNormalized($integration, $normalized);
                }
            } elseif (str_starts_with($event, 'fulfillments/')) {
                $normalized = $shopifyNormalizer->normalizeFulfillment($data);
                if (!empty($normalized['external_fulfillment_id'])) {
                    $shopifyFulfillments->upsertNormalized($integration, $normalized);
                }
            } elseif (str_starts_with($event, 'transaction.') || str_starts_with($event, 'payment.')) {
                if ($event === 'payment.failed' && empty($data['status']) && empty($data['payment_status'])) {
                    $data['status'] = 'failed';
                }
                $normalized = $driver->normalizePayment($data);
                if (!empty($normalized['external_payment_id'])) {
                    $paymentSync->upsertNormalized($integration, $normalized);
                }
            } elseif (str_contains($event, 'abandoned') || str_starts_with($event, 'cart.')) {
                $normalized = $driver->normalizeAbandonedCart($data);
                if (!empty($normalized['external_cart_id'])) {
                    $cartSync->upsertNormalized($integration, $normalized);
                }
            } elseif ($event === 'app/scopes_update') {
                if (!empty($data['current']) && is_array($data['current'])) {
                    $integration->update(['scopes' => $data['current']]);
                }
            } elseif ($event === 'app.uninstalled' || $event === 'app/uninstalled') {
                $integration->update([
                    'access_token' => null,
                    'refresh_token' => null,
                    'connection_status' => EcommerceIntegration::STATUS_DISCONNECTED,
                ]);
            }

            $log->update([
                'processing_status' => EcommerceWebhookLog::STATUS_PROCESSED,
                'error_message' => null,
                'processed_at' => now(),
            ]);
        } catch (Throwable $e) {
            $log->update([
                'processing_status' => EcommerceWebhookLog::STATUS_FAILED,
                'error_message' => $e->getMessage(),
                'processed_at' => now(),
            ]);
            throw $e;
        }
    }
}

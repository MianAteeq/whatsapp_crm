<?php

namespace App\Modules\Ecommerce\Services;

use App\Modules\Ecommerce\Jobs\AbandonedCartRecoveryJob;
use App\Modules\Ecommerce\Models\EcommerceAbandonedCart;
use App\Modules\Ecommerce\Models\EcommerceCartItem;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceSyncLog;
use App\Services\Workflow\WorkflowTriggerManager;
use Illuminate\Support\Facades\DB;
use Throwable;

class AbandonedCartSyncService
{
    public function __construct(
        protected EcommerceProviderManager $providers,
        protected CustomerSyncService $customerSync
    ) {}

    public function syncAll(EcommerceIntegration $integration, string $syncType = 'manual', ?array $params = []): EcommerceSyncLog
    {
        $log = EcommerceSyncLog::create([
            'tenant_id' => $integration->tenant_id,
            'integration_id' => $integration->id,
            'entity_type' => 'abandoned_carts',
            'sync_type' => $syncType,
            'status' => EcommerceSyncLog::STATUS_RUNNING,
            'started_at' => now(),
        ]);

        $processed = $created = $updated = $failed = 0;

        try {
            $driver = $this->providers->driver($integration->provider);
            $page = 1;

            do {
                $query = array_merge($params ?? [], ['page' => $page, 'per_page' => 50]);
                $response = $driver->getAbandonedCarts($integration, $query);
                $rows = $response['data'] ?? [];

                foreach ($rows as $raw) {
                    $processed++;
                    try {
                        $normalized = $driver->normalizeAbandonedCart($raw);
                        if (empty($normalized['external_cart_id'])) {
                            $failed++;
                            continue;
                        }
                        [, $wasCreated] = $this->upsertNormalized($integration, $normalized);
                        $wasCreated ? $created++ : $updated++;
                    } catch (Throwable) {
                        $failed++;
                    }
                }

                $pagination = $response['pagination'] ?? [];
                $totalPages = (int) ($pagination['totalPages'] ?? $pagination['total_pages'] ?? 1);
                $page++;
            } while ($page <= $totalPages && !empty($rows));

            $log->update([
                'records_processed' => $processed,
                'records_created' => $created,
                'records_updated' => $updated,
                'records_failed' => $failed,
                'status' => EcommerceSyncLog::STATUS_COMPLETED,
                'completed_at' => now(),
            ]);
        } catch (Throwable $e) {
            $log->update([
                'records_processed' => $processed,
                'records_created' => $created,
                'records_updated' => $updated,
                'records_failed' => $failed,
                'status' => EcommerceSyncLog::STATUS_FAILED,
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
            ]);
        }

        return $log;
    }

    /**
     * @return array{0: EcommerceAbandonedCart, 1: bool}
     */
    public function upsertNormalized(EcommerceIntegration $integration, array $normalized): array
    {
        $existing = EcommerceAbandonedCart::where('integration_id', $integration->id)
            ->where('external_cart_id', $normalized['external_cart_id'])
            ->first();

        $customer = null;
        if (!empty($normalized['customer']['external_customer_id'])) {
            [$customer] = $this->customerSync->upsertNormalized($integration, $normalized['customer']);
        }

        $cart = DB::transaction(function () use ($integration, $normalized, $customer, $existing) {
            $cart = EcommerceAbandonedCart::updateOrCreate(
                [
                    'integration_id' => $integration->id,
                    'external_cart_id' => $normalized['external_cart_id'],
                ],
                [
                    'tenant_id' => $integration->tenant_id,
                    'ecommerce_customer_id' => $customer?->id ?? $existing?->ecommerce_customer_id,
                    'customer_email' => $normalized['customer_email'] ?? $existing?->customer_email,
                    'customer_phone' => $normalized['customer_phone'] ?? $existing?->customer_phone,
                    'cart_total' => $normalized['cart_total'],
                    'currency' => $normalized['currency'],
                    'recovery_url' => $normalized['recovery_url'] ?? $existing?->recovery_url,
                    'cart_status' => $normalized['cart_status'],
                    'abandoned_at' => $normalized['abandoned_at'],
                    'recovered_at' => $normalized['recovered_at'] ?? $existing?->recovered_at,
                    'metadata' => $normalized['metadata'],
                ]
            );

            if (!empty($normalized['items'])) {
                $cart->items()->delete();
                foreach ($normalized['items'] as $item) {
                    EcommerceCartItem::create([
                        'abandoned_cart_id' => $cart->id,
                        'external_product_id' => $item['external_product_id'],
                        'product_name' => $item['product_name'],
                        'sku' => $item['sku'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'metadata' => $item['metadata'],
                    ]);
                }
            }

            return $cart;
        });

        $wasCreated = !$existing;
        $isNewlyRecovered = $cart->cart_status === EcommerceAbandonedCart::STATUS_RECOVERED
            && $existing?->cart_status !== EcommerceAbandonedCart::STATUS_RECOVERED;

        $event = $isNewlyRecovered ? 'ecommerce.cart.recovered' : ($wasCreated ? 'ecommerce.cart.abandoned' : null);

        if ($event) {
            try {
                WorkflowTriggerManager::dispatchEvent($event, $integration->tenant_id, [
                    'contact' => $customer?->contact,
                    'integration' => $integration,
                    'abandoned_cart' => $cart,
                    'cart_value' => (float) $cart->cart_total,
                    'cart_status' => $cart->cart_status,
                ]);
            } catch (Throwable) {
                // Non-fatal
            }
        }

        if ($wasCreated && $cart->cart_status === EcommerceAbandonedCart::STATUS_ABANDONED && $cart->recovery_message_sent_at === null) {
            AbandonedCartRecoveryJob::dispatch($cart->id);
        }

        return [$cart, $wasCreated];
    }
}

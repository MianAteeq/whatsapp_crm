<?php

namespace App\Modules\Ecommerce\Services;

use App\Modules\Ecommerce\Models\EcommerceAbandonedCart;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceOrder;
use App\Modules\Ecommerce\Models\EcommerceOrderItem;
use App\Modules\Ecommerce\Models\EcommerceSyncLog;
use App\Services\Workflow\WorkflowTriggerManager;
use Illuminate\Support\Facades\DB;
use Throwable;

class OrderSyncService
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
            'entity_type' => 'orders',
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
                if ($syncType === 'incremental' && $integration->last_synced_at) {
                    $query['from_date'] = $integration->last_synced_at->format('Y-m-d');
                }

                $response = $driver->getOrders($integration, $query);
                $rows = $response['data'] ?? [];
                foreach ($rows as $raw) {
                    $processed++;
                    try {
                        $normalized = $driver->normalizeOrder($raw);
                        if (empty($normalized['external_order_id'])) {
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
     * @return array{0: EcommerceOrder, 1: bool}
     */
    public function upsertNormalized(EcommerceIntegration $integration, array $normalized): array
    {
        $existing = EcommerceOrder::where('integration_id', $integration->id)
            ->where('external_order_id', $normalized['external_order_id'])
            ->first();

        $customer = null;
        if (!empty($normalized['customer']['external_customer_id'])) {
            [$customer] = $this->customerSync->upsertNormalized($integration, $normalized['customer']);
        }

        $order = DB::transaction(function () use ($integration, $normalized, $customer, $existing) {
            $order = EcommerceOrder::updateOrCreate(
                [
                    'integration_id' => $integration->id,
                    'external_order_id' => $normalized['external_order_id'],
                ],
                [
                    'tenant_id' => $integration->tenant_id,
                    'ecommerce_customer_id' => $customer?->id ?? $existing?->ecommerce_customer_id,
                    'order_number' => $normalized['order_number'],
                    'order_status' => $normalized['order_status'],
                    'payment_status' => $normalized['payment_status'],
                    'fulfillment_status' => $normalized['fulfillment_status'],
                    'subtotal' => $normalized['subtotal'],
                    'discount' => $normalized['discount'],
                    'shipping_amount' => $normalized['shipping_amount'],
                    'tax_amount' => $normalized['tax_amount'],
                    'total_amount' => $normalized['total_amount'],
                    'currency' => $normalized['currency'],
                    'order_date' => $normalized['order_date'],
                    'metadata' => $normalized['metadata'],
                    'last_synced_at' => now(),
                ]
            );

            if (!empty($normalized['items'])) {
                $order->items()->delete();
                foreach ($normalized['items'] as $item) {
                    EcommerceOrderItem::create([
                        'order_id' => $order->id,
                        'external_product_id' => $item['external_product_id'],
                        'product_name' => $item['product_name'],
                        'sku' => $item['sku'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'total_price' => $item['total_price'],
                        'metadata' => $item['metadata'],
                    ]);
                }
            }

            // Mark matching abandoned cart recovered if customer placed an order
            if ($customer) {
                EcommerceAbandonedCart::where('integration_id', $integration->id)
                    ->where('ecommerce_customer_id', $customer->id)
                    ->where('cart_status', EcommerceAbandonedCart::STATUS_ABANDONED)
                    ->update([
                        'cart_status' => EcommerceAbandonedCart::STATUS_RECOVERED,
                        'recovered_at' => now(),
                    ]);
            }

            return $order;
        });

        $wasCreated = !$existing;
        $this->dispatchOrderEvents($integration, $order, $existing, $customer?->contact);

        return [$order, $wasCreated];
    }

    protected function dispatchOrderEvents(EcommerceIntegration $integration, EcommerceOrder $order, ?EcommerceOrder $previous, $contact): void
    {
        $payload = [
            'contact' => $contact,
            'integration' => $integration,
            'order' => $order,
            'order_total' => (float) $order->total_amount,
            'order_status' => $order->order_status,
            'payment_status' => $order->payment_status,
        ];

        $events = [];
        if (!$previous) {
            $events[] = 'ecommerce.order.created';
        } else {
            $events[] = 'ecommerce.order.updated';
        }

        if ($order->payment_status === 'paid' && $previous?->payment_status !== 'paid') {
            $events[] = 'ecommerce.order.paid';
        }
        if (in_array($order->order_status, ['canceled', 'cancelled'], true) && !in_array($previous?->order_status, ['canceled', 'cancelled'], true)) {
            $events[] = 'ecommerce.order.cancelled';
        }
        if (in_array($order->fulfillment_status, ['fulfilled', 'delivered', 'shipped'], true) && $previous?->fulfillment_status !== $order->fulfillment_status) {
            $events[] = 'ecommerce.order.fulfilled';
        }

        foreach ($events as $event) {
            try {
                WorkflowTriggerManager::dispatchEvent($event, $integration->tenant_id, $payload);
            } catch (Throwable) {
                // Non-fatal
            }
        }
    }
}

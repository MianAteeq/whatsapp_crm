<?php

namespace App\Modules\Ecommerce\Services;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceOrder;
use App\Modules\Ecommerce\Models\EcommercePayment;
use App\Modules\Ecommerce\Models\EcommerceSyncLog;
use App\Services\Workflow\WorkflowTriggerManager;
use Throwable;

class PaymentSyncService
{
    public function __construct(
        protected EcommerceProviderManager $providers
    ) {}

    public function syncAll(EcommerceIntegration $integration, string $syncType = 'manual', ?array $params = []): EcommerceSyncLog
    {
        $log = EcommerceSyncLog::create([
            'tenant_id' => $integration->tenant_id,
            'integration_id' => $integration->id,
            'entity_type' => 'payments',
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
                $response = $driver->getPayments($integration, $query);
                $rows = $response['data'] ?? [];

                foreach ($rows as $raw) {
                    $processed++;
                    try {
                        $normalized = $driver->normalizePayment($raw);
                        if (empty($normalized['external_payment_id'])) {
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
     * @return array{0: EcommercePayment, 1: bool}
     */
    public function upsertNormalized(EcommerceIntegration $integration, array $normalized): array
    {
        $existing = EcommercePayment::where('integration_id', $integration->id)
            ->where('external_payment_id', $normalized['external_payment_id'])
            ->first();

        $order = null;
        if (!empty($normalized['external_order_id'])) {
            $order = EcommerceOrder::where('integration_id', $integration->id)
                ->where('external_order_id', $normalized['external_order_id'])
                ->first();
        }

        $payment = EcommercePayment::updateOrCreate(
            [
                'integration_id' => $integration->id,
                'external_payment_id' => $normalized['external_payment_id'],
            ],
            [
                'tenant_id' => $integration->tenant_id,
                'order_id' => $order?->id ?? $existing?->order_id,
                'payment_method' => $normalized['payment_method'],
                'payment_status' => $normalized['payment_status'],
                'transaction_amount' => $normalized['transaction_amount'],
                'currency' => $normalized['currency'],
                'transaction_date' => $normalized['transaction_date'],
                'metadata' => $normalized['metadata'],
            ]
        );

        $event = match ($payment->payment_status) {
            'completed', 'paid', 'captured', 'settled' => 'ecommerce.payment.completed',
            'refunded', 'partially_refunded' => 'ecommerce.payment.refunded',
            'failed', 'declined' => 'ecommerce.payment.failed',
            default => 'ecommerce.payment.pending',
        };

        try {
            WorkflowTriggerManager::dispatchEvent($event, $integration->tenant_id, [
                'contact' => $order?->customer?->contact,
                'integration' => $integration,
                'payment' => $payment,
                'order' => $order,
                'payment_status' => $payment->payment_status,
            ]);
        } catch (Throwable) {
            // Non-fatal
        }

        return [$payment, !$existing];
    }
}

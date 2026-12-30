<?php

namespace App\Modules\Ecommerce\Services\Shopify;

use App\Modules\Ecommerce\Models\EcommerceFulfillment;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceOrder;
use App\Services\Workflow\WorkflowTriggerManager;
use Throwable;

class ShopifyFulfillmentService
{
    public function __construct(
        protected ShopifyOrderService $orders,
        protected ShopifyNormalizer $normalizer,
        protected WorkflowTriggerManager $triggers
    ) {}

    public function syncFromOrders(EcommerceIntegration $integration): array
    {
        $cursor = null;
        $created = 0;
        $updated = 0;

        do {
            $resp = $this->orders->list($integration, ['cursor' => $cursor, 'per_page' => 50]);
            foreach ($resp['data'] as $order) {
                $orderId = $this->normalizer->stripGid((string) ($order['id'] ?? ''));
                foreach (($order['fulfillments'] ?? []) as $rawFulfillment) {
                    $norm = $this->normalizer->normalizeFulfillment($rawFulfillment, $orderId);
                    if (empty($norm['external_fulfillment_id'])) {
                        continue;
                    }
                    $res = $this->upsertNormalized($integration, $norm);
                    $res['created'] ? $created++ : $updated++;
                }
            }
            $cursor = !empty($resp['pagination']['hasNextPage']) ? ($resp['pagination']['endCursor'] ?? null) : null;
        } while ($cursor);

        return ['created' => $created, 'updated' => $updated];
    }

    public function upsertNormalized(EcommerceIntegration $integration, array $data): array
    {
        $order = !empty($data['external_order_id'])
            ? EcommerceOrder::where('integration_id', $integration->id)
                ->where('external_order_id', $data['external_order_id'])
                ->first()
            : null;

        $existing = EcommerceFulfillment::where('integration_id', $integration->id)
            ->where('external_fulfillment_id', $data['external_fulfillment_id'])
            ->first();

        $isNew = !$existing;
        $fulfillment = EcommerceFulfillment::updateOrCreate(
            [
                'integration_id' => $integration->id,
                'external_fulfillment_id' => $data['external_fulfillment_id'],
            ],
            [
                'tenant_id' => $integration->tenant_id,
                'order_id' => $order?->id,
                'external_order_id' => $data['external_order_id'] ?? null,
                'status' => $data['status'] ?? 'success',
                'tracking_number' => $data['tracking_number'] ?? null,
                'tracking_url' => $data['tracking_url'] ?? null,
                'shipping_company' => $data['shipping_company'] ?? null,
                'fulfilled_at' => $data['fulfilled_at'] ?? now(),
                'metadata' => $data['metadata'] ?? [],
            ]
        );

        try {
            $contact = $order?->customer?->contact;
            $this->triggers->fire(
                $isNew ? 'ecommerce.fulfillment.created' : 'ecommerce.fulfillment.updated',
                $integration->tenant_id,
                [
                    'provider' => 'shopify',
                    'integration_id' => $integration->id,
                    'fulfillment_id' => $fulfillment->id,
                    'external_fulfillment_id' => $fulfillment->external_fulfillment_id,
                    'order_id' => $order?->id,
                    'order_number' => $order?->order_number,
                    'status' => $fulfillment->status,
                    'tracking_number' => $fulfillment->tracking_number,
                    'tracking_url' => $fulfillment->tracking_url,
                    'shipping_company' => $fulfillment->shipping_company,
                    'contact' => $contact,
                ]
            );
        } catch (Throwable) {
            // Non-fatal
        }

        return ['fulfillment' => $fulfillment, 'created' => $isNew];
    }
}

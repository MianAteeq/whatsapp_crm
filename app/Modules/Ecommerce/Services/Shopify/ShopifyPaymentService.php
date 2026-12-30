<?php

namespace App\Modules\Ecommerce\Services\Shopify;

use App\Modules\Ecommerce\Models\EcommerceIntegration;

class ShopifyPaymentService
{
    public function __construct(protected ShopifyOrderService $orders) {}

    public function listFromOrders(EcommerceIntegration $integration, array $params = []): array
    {
        $ordersResp = $this->orders->list($integration, $params);
        $payments = [];

        foreach ($ordersResp['data'] as $order) {
            if (!is_array($order) || empty($order['id'])) {
                continue;
            }
            $txs = $order['transactions'] ?? [];
            if (!empty($txs)) {
                foreach ($txs as $tx) {
                    $tx['order_id'] = $order['id'];
                    $payments[] = $tx;
                }
            } else {
                $payments[] = [
                    'id' => $order['id'],
                    'order_id' => $order['id'],
                    'displayFinancialStatus' => $order['displayFinancialStatus'] ?? 'PENDING',
                    'totalPriceSet' => $order['totalPriceSet'] ?? null,
                    'createdAt' => $order['createdAt'] ?? now()->toDateTimeString(),
                ];
            }
        }

        return [
            'data' => $payments,
            'pagination' => $ordersResp['pagination'],
        ];
    }
}

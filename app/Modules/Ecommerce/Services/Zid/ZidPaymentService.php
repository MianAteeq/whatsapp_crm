<?php

namespace App\Modules\Ecommerce\Services\Zid;

use App\Modules\Ecommerce\Models\EcommerceIntegration;

class ZidPaymentService
{
    public function __construct(protected ZidOrderService $orders) {}

    /**
     * Zid reports payment status on order records and payment/refund webhooks rather than a separate settlement endpoint.
     */
    public function listFromOrders(EcommerceIntegration $integration, array $params = []): array
    {
        $ordersResponse = $this->orders->list($integration, $params);
        $payments = [];

        foreach ($ordersResponse['data'] as $order) {
            if (!is_array($order) || empty($order['id'])) {
                continue;
            }
            $payments[] = [
                'id' => 'zid_ord_' . $order['id'],
                'order_id' => $order['id'],
                'payment_method' => $order['payment']['method']['name'] ?? $order['payment_method'] ?? 'zid',
                'payment_status' => $order['payment_status'] ?? 'pending',
                'amount' => $order['order_total'] ?? $order['total'] ?? 0,
                'currency' => $order['currency_code'] ?? 'SAR',
                'created_at' => $order['created_at'] ?? now()->toDateTimeString(),
                'raw_order_payment' => $order['payment'] ?? null,
            ];
        }

        return [
            'data' => $payments,
            'pagination' => $ordersResponse['pagination'],
        ];
    }
}

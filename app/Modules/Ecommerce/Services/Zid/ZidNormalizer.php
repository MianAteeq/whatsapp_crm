<?php

namespace App\Modules\Ecommerce\Services\Zid;

class ZidNormalizer
{
    public function normalizeCustomer(array $raw): array
    {
        $first = trim((string) ($raw['first_name'] ?? ''));
        $last = trim((string) ($raw['last_name'] ?? ''));
        $fullName = trim((string) ($raw['name'] ?? "{$first} {$last}"));
        $mobile = (string) ($raw['mobile'] ?? $raw['phone'] ?? '');

        return [
            'external_customer_id' => (string) ($raw['id'] ?? $raw['customer_id'] ?? ''),
            'name' => $fullName !== '' ? $fullName : null,
            'email' => !empty($raw['email']) ? (string) $raw['email'] : null,
            'phone' => $mobile !== '' ? $mobile : null,
            'country' => $raw['country']['name'] ?? $raw['country'] ?? ($raw['country_code'] ?? null),
            'city' => $raw['city']['name'] ?? $raw['city'] ?? null,
            'orders_count' => (int) ($raw['orders_count'] ?? 0),
            'total_spent' => (float) ($raw['total_spent'] ?? $raw['orders_total'] ?? 0),
            'metadata' => $raw,
        ];
    }

    public function normalizeOrder(array $raw): array
    {
        $statusRaw = is_array($raw['order_status'] ?? null)
            ? ($raw['order_status']['code'] ?? $raw['order_status']['name'] ?? 'pending')
            : ($raw['order_status'] ?? $raw['status'] ?? 'pending');

        $paymentStatusRaw = is_array($raw['payment_status'] ?? null)
            ? ($raw['payment_status']['code'] ?? $raw['payment_status']['name'] ?? 'pending')
            : ($raw['payment_status'] ?? 'pending');

        $fulfillmentStatus = is_array($raw['shipping'] ?? null)
            ? ($raw['shipping']['status']['code'] ?? $raw['shipping']['status'] ?? null)
            : ($raw['fulfillment_status'] ?? null);

        $items = [];
        foreach (($raw['products'] ?? $raw['items'] ?? []) as $item) {
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $unitPrice = (float) ($item['price'] ?? $item['unit_price'] ?? 0);
            $totalPrice = (float) ($item['total'] ?? $item['total_price'] ?? ($unitPrice * $qty));

            $items[] = [
                'external_product_id' => isset($item['id']) ? (string) $item['id'] : (isset($item['product_id']) ? (string) $item['product_id'] : null),
                'product_name' => (string) ($item['name'] ?? $item['product_name'] ?? 'Product'),
                'sku' => $item['sku'] ?? null,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'total_price' => $totalPrice,
                'metadata' => $item,
            ];
        }

        return [
            'external_order_id' => (string) ($raw['id'] ?? $raw['order_id'] ?? ''),
            'order_number' => (string) ($raw['code'] ?? $raw['order_number'] ?? $raw['id'] ?? ''),
            'order_status' => strtolower((string) $statusRaw),
            'payment_status' => strtolower((string) $paymentStatusRaw),
            'fulfillment_status' => $fulfillmentStatus ? strtolower((string) $fulfillmentStatus) : null,
            'subtotal' => (float) ($raw['sub_total'] ?? $raw['subtotal'] ?? 0),
            'discount' => (float) ($raw['discount'] ?? $raw['coupon_discount'] ?? 0),
            'shipping_amount' => (float) ($raw['shipping_cost'] ?? $raw['shipping_amount'] ?? 0),
            'tax_amount' => (float) ($raw['tax_amount'] ?? $raw['vat'] ?? 0),
            'total_amount' => (float) ($raw['order_total'] ?? $raw['total'] ?? 0),
            'currency' => (string) ($raw['currency_code'] ?? $raw['currency']['code'] ?? $raw['currency'] ?? 'SAR'),
            'order_date' => $raw['created_at'] ?? now()->toDateTimeString(),
            'customer' => is_array($raw['customer'] ?? null) ? $this->normalizeCustomer($raw['customer']) : null,
            'items' => $items,
            'metadata' => $raw,
        ];
    }

    public function normalizePayment(array $raw): array
    {
        $orderId = (string) ($raw['order_id'] ?? $raw['id'] ?? '');
        $txId = (string) ($raw['transaction_reference'] ?? $raw['transaction_id'] ?? ($orderId !== '' ? "zid_ord_{$orderId}" : ''));
        $method = is_array($raw['payment'] ?? null)
            ? ($raw['payment']['method']['name'] ?? $raw['payment']['method']['code'] ?? 'zid_payment')
            : ($raw['payment_method'] ?? 'zid_payment');

        $status = is_array($raw['payment_status'] ?? null)
            ? ($raw['payment_status']['code'] ?? 'pending')
            : ($raw['payment_status'] ?? $raw['status'] ?? 'pending');

        return [
            'external_payment_id' => $txId,
            'external_order_id' => $orderId !== '' ? $orderId : null,
            'payment_method' => strtolower((string) $method),
            'payment_status' => strtolower((string) $status),
            'transaction_amount' => (float) ($raw['amount'] ?? $raw['order_total'] ?? $raw['total'] ?? 0),
            'currency' => (string) ($raw['currency_code'] ?? $raw['currency'] ?? 'SAR'),
            'transaction_date' => $raw['updated_at'] ?? $raw['created_at'] ?? now()->toDateTimeString(),
            'metadata' => $raw,
        ];
    }

    public function normalizeAbandonedCart(array $raw): array
    {
        $customer = is_array($raw['customer'] ?? null) ? $this->normalizeCustomer($raw['customer']) : null;
        $items = [];
        foreach (($raw['products'] ?? $raw['items'] ?? []) as $item) {
            $items[] = [
                'external_product_id' => isset($item['id']) ? (string) $item['id'] : (isset($item['product_id']) ? (string) $item['product_id'] : null),
                'product_name' => (string) ($item['name'] ?? 'Item'),
                'sku' => $item['sku'] ?? null,
                'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                'unit_price' => (float) ($item['price'] ?? 0),
                'metadata' => $item,
            ];
        }

        $isCompleted = !empty($raw['order_id']) || ($raw['phase'] ?? '') === 'completed' || !empty($raw['completed_at']);

        return [
            'external_cart_id' => (string) ($raw['id'] ?? $raw['uuid'] ?? ''),
            'customer' => $customer,
            'customer_email' => $customer['email'] ?? ($raw['customer_email'] ?? null),
            'customer_phone' => $customer['phone'] ?? ($raw['customer_mobile'] ?? $raw['customer_phone'] ?? null),
            'cart_total' => (float) ($raw['total'] ?? $raw['cart_total'] ?? 0),
            'currency' => (string) ($raw['currency_code'] ?? $raw['currency'] ?? 'SAR'),
            'recovery_url' => $raw['url'] ?? ($raw['recovery_url'] ?? null),
            'cart_status' => $isCompleted ? 'recovered' : 'abandoned',
            'abandoned_at' => $raw['created_at'] ?? now()->toDateTimeString(),
            'recovered_at' => $raw['completed_at'] ?? ($isCompleted ? now()->toDateTimeString() : null),
            'items' => $items,
            'metadata' => $raw,
        ];
    }
}

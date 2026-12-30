<?php

namespace App\Modules\Ecommerce\Services\Shopify;

class ShopifyNormalizer
{
    public function stripGid(?string $gid): string
    {
        $val = (string) ($gid ?? '');
        if ($val === '') {
            return '';
        }

        return str_contains($val, '/') ? basename($val) : $val;
    }

    public function toGid(string $type, string $id): string
    {
        if (str_starts_with($id, 'gid://shopify/')) {
            return $id;
        }

        return "gid://shopify/{$type}/{$id}";
    }

    public function normalizeCustomer(array $raw): array
    {
        // Supports both GraphQL Customer node and webhook JSON payload
        $externalId = $this->stripGid((string) ($raw['id'] ?? $raw['admin_graphql_api_id'] ?? ''));
        $first = trim((string) ($raw['firstName'] ?? $raw['first_name'] ?? ''));
        $last = trim((string) ($raw['lastName'] ?? $raw['last_name'] ?? ''));
        $fullName = trim("{$first} {$last}");
        if ($fullName === '') {
            $fullName = trim((string) ($raw['displayName'] ?? $raw['name'] ?? ''));
        }

        $address = $raw['defaultAddress'] ?? $raw['default_address'] ?? [];
        $phone = $raw['phone'] ?? ($address['phone'] ?? null);
        $marketing = $raw['emailMarketingConsent']['marketingState']
            ?? $raw['smsMarketingConsent']['marketingState']
            ?? ($raw['accepts_marketing'] ?? null);

        return [
            'external_customer_id' => $externalId,
            'name' => $fullName !== '' ? $fullName : null,
            'email' => $raw['email'] ?? null,
            'phone' => $phone,
            'country' => $address['country'] ?? $address['countryCodeV2'] ?? null,
            'city' => $address['city'] ?? null,
            'orders_count' => (int) ($raw['numberOfOrders'] ?? $raw['orders_count'] ?? 0),
            'total_spent' => (float) ($raw['amountSpent']['amount'] ?? $raw['total_spent'] ?? 0),
            'metadata' => [
                'first_name' => $first ?: null,
                'last_name' => $last ?: null,
                'state' => $address['province'] ?? $address['provinceCode'] ?? null,
                'postal_code' => $address['zip'] ?? null,
                'address1' => $address['address1'] ?? null,
                'tags' => $raw['tags'] ?? [],
                'marketing_consent' => $marketing,
                'created_at' => $raw['createdAt'] ?? $raw['created_at'] ?? null,
                'updated_at' => $raw['updatedAt'] ?? $raw['updated_at'] ?? null,
            ],
        ];
    }

    public function normalizeOrder(array $raw): array
    {
        $externalId = $this->stripGid((string) ($raw['id'] ?? $raw['admin_graphql_api_id'] ?? ''));
        $orderNumber = (string) ($raw['name'] ?? $raw['order_number'] ?? $externalId);

        $financial = strtoupper((string) ($raw['displayFinancialStatus'] ?? $raw['financial_status'] ?? 'PENDING'));
        $fulfillment = strtoupper((string) ($raw['displayFulfillmentStatus'] ?? $raw['fulfillment_status'] ?? 'UNFULFILLED'));

        $orderStatus = match (true) {
            !empty($raw['cancelledAt'] ?? $raw['cancelled_at']) => 'cancelled',
            $financial === 'REFUNDED' => 'refunded',
            $fulfillment === 'FULFILLED' => 'completed',
            $fulfillment === 'IN_PROGRESS' || $fulfillment === 'PARTIALLY_FULFILLED' => 'processing',
            default => 'pending',
        };

        $paymentStatus = match ($financial) {
            'PAID' => 'paid',
            'PARTIALLY_PAID' => 'partially_paid',
            'AUTHORIZED' => 'authorized',
            'REFUNDED' => 'refunded',
            'PARTIALLY_REFUNDED' => 'partially_refunded',
            'VOIDED', 'EXPIRED' => 'failed',
            default => 'pending',
        };

        $fulfillmentStatus = match ($fulfillment) {
            'FULFILLED' => 'fulfilled',
            'PARTIALLY_FULFILLED' => 'partial',
            'IN_PROGRESS' => 'in_progress',
            default => 'unfulfilled',
        };

        $currency = (string) (
            $raw['totalPriceSet']['shopMoney']['currencyCode']
            ?? $raw['currencyCode']
            ?? $raw['currency']
            ?? 'USD'
        );

        $subtotal = (float) ($raw['subtotalPriceSet']['shopMoney']['amount'] ?? $raw['subtotal_price'] ?? 0);
        $discount = (float) ($raw['totalDiscountsSet']['shopMoney']['amount'] ?? $raw['total_discounts'] ?? 0);
        $shipping = (float) ($raw['totalShippingPriceSet']['shopMoney']['amount'] ?? $raw['total_shipping_price_set']['shop_money']['amount'] ?? 0);
        $tax = (float) ($raw['totalTaxSet']['shopMoney']['amount'] ?? $raw['total_tax'] ?? 0);
        $total = (float) ($raw['totalPriceSet']['shopMoney']['amount'] ?? $raw['total_price'] ?? 0);

        $rawItems = $raw['lineItems']['nodes'] ?? $raw['line_items'] ?? [];
        $items = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $unit = (float) ($item['originalUnitPriceSet']['shopMoney']['amount'] ?? $item['price'] ?? 0);
            $prodId = $this->stripGid((string) ($item['product']['id'] ?? $item['product_id'] ?? ''));
            $items[] = [
                'external_product_id' => $prodId ?: null,
                'product_name' => (string) ($item['title'] ?? $item['name'] ?? 'Item'),
                'sku' => $item['sku'] ?? null,
                'quantity' => $qty,
                'unit_price' => $unit,
                'total_price' => round($unit * $qty, 2),
                'metadata' => [
                    'variant_id' => $this->stripGid((string) ($item['variant']['id'] ?? $item['variant_id'] ?? '')),
                ],
            ];
        }

        $customer = !empty($raw['customer']) && is_array($raw['customer'])
            ? $this->normalizeCustomer($raw['customer'])
            : null;

        return [
            'external_order_id' => $externalId,
            'order_number' => $orderNumber,
            'order_status' => $orderStatus,
            'payment_status' => $paymentStatus,
            'fulfillment_status' => $fulfillmentStatus,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'shipping_amount' => $shipping,
            'tax_amount' => $tax,
            'total_amount' => $total,
            'currency' => $currency,
            'order_date' => $raw['createdAt'] ?? $raw['created_at'] ?? now()->toDateTimeString(),
            'customer' => $customer,
            'items' => $items,
            'metadata' => [
                'financial_status' => $financial,
                'fulfillment_status_raw' => $fulfillment,
                'cancelled_at' => $raw['cancelledAt'] ?? $raw['cancelled_at'] ?? null,
                'cancel_reason' => $raw['cancelReason'] ?? $raw['cancel_reason'] ?? null,
                'updated_at' => $raw['updatedAt'] ?? $raw['updated_at'] ?? null,
            ],
        ];
    }

    public function normalizePayment(array $raw): array
    {
        $txId = $this->stripGid((string) ($raw['id'] ?? $raw['admin_graphql_api_id'] ?? ''));
        $orderId = $this->stripGid((string) ($raw['order_id'] ?? $raw['order']['id'] ?? ''));
        $rawStatus = strtoupper((string) ($raw['status'] ?? $raw['displayFinancialStatus'] ?? $raw['financial_status'] ?? 'PENDING'));
        $kind = strtoupper((string) ($raw['kind'] ?? ''));

        $status = match (true) {
            $kind === 'REFUND' && $rawStatus === 'SUCCESS' => 'refunded',
            $rawStatus === 'SUCCESS' || $rawStatus === 'PAID' => 'completed',
            $rawStatus === 'PARTIALLY_REFUNDED' => 'partially_refunded',
            $rawStatus === 'REFUNDED' => 'refunded',
            $rawStatus === 'FAILURE' || $rawStatus === 'ERROR' || $rawStatus === 'VOIDED' => 'failed',
            $rawStatus === 'AUTHORIZED' => 'authorized',
            default => 'pending',
        };

        $amount = (float) ($raw['amountSet']['shopMoney']['amount'] ?? $raw['amount'] ?? $raw['totalPriceSet']['shopMoney']['amount'] ?? $raw['total_price'] ?? 0);
        $currency = (string) ($raw['amountSet']['shopMoney']['currencyCode'] ?? $raw['currency'] ?? $raw['totalPriceSet']['shopMoney']['currencyCode'] ?? 'USD');

        return [
            'external_payment_id' => $txId ?: ('shp_ord_' . $orderId),
            'external_order_id' => $orderId ?: null,
            'payment_method' => (string) ($raw['gateway'] ?? $raw['formattedGateway'] ?? 'shopify_payments'),
            'payment_status' => $status,
            'transaction_amount' => $amount,
            'currency' => $currency,
            'transaction_date' => $raw['createdAt'] ?? $raw['created_at'] ?? now()->toDateTimeString(),
            'metadata' => [
                'kind' => $kind ?: null,
                'raw_status' => $rawStatus,
            ],
        ];
    }

    public function normalizeProduct(array $raw): array
    {
        $externalId = $this->stripGid((string) ($raw['id'] ?? $raw['admin_graphql_api_id'] ?? ''));
        $rawVariants = $raw['variants']['nodes'] ?? $raw['variants'] ?? [];
        $variants = [];
        $prices = [];

        foreach ($rawVariants as $variant) {
            if (!is_array($variant)) {
                continue;
            }
            $price = (float) ($variant['price'] ?? 0);
            $prices[] = $price;
            $variants[] = [
                'id' => $this->stripGid((string) ($variant['id'] ?? '')),
                'title' => $variant['title'] ?? null,
                'sku' => $variant['sku'] ?? null,
                'price' => $price,
                'inventory_quantity' => $variant['inventoryQuantity'] ?? $variant['inventory_quantity'] ?? null,
            ];
        }

        $imageUrl = $raw['featuredMedia']['preview']['image']['url']
            ?? $raw['featuredImage']['url']
            ?? $raw['image']['src']
            ?? ($raw['images'][0]['src'] ?? null);

        return [
            'external_product_id' => $externalId,
            'title' => (string) ($raw['title'] ?? 'Untitled Product'),
            'description' => $raw['descriptionHtml'] ?? $raw['body_html'] ?? $raw['description'] ?? null,
            'status' => strtolower((string) ($raw['status'] ?? 'active')),
            'handle' => $raw['handle'] ?? null,
            'image_url' => $imageUrl,
            'variants' => $variants,
            'min_price' => !empty($prices) ? min($prices) : 0,
            'total_inventory' => $raw['totalInventory'] ?? null,
            'product_created_at' => $raw['createdAt'] ?? $raw['created_at'] ?? null,
            'product_updated_at' => $raw['updatedAt'] ?? $raw['updated_at'] ?? null,
            'metadata' => [
                'vendor' => $raw['vendor'] ?? null,
                'product_type' => $raw['productType'] ?? $raw['product_type'] ?? null,
                'tags' => $raw['tags'] ?? [],
            ],
        ];
    }

    public function normalizeFulfillment(array $raw, ?string $fallbackOrderId = null): array
    {
        $externalId = $this->stripGid((string) ($raw['id'] ?? $raw['admin_graphql_api_id'] ?? ''));
        $orderId = $this->stripGid((string) ($raw['order']['id'] ?? $raw['order_id'] ?? $fallbackOrderId ?? ''));
        $trackingInfo = $raw['trackingInfo'][0] ?? [];

        return [
            'external_fulfillment_id' => $externalId,
            'external_order_id' => $orderId ?: null,
            'status' => strtolower((string) ($raw['status'] ?? 'success')),
            'tracking_number' => $trackingInfo['number'] ?? $raw['tracking_number'] ?? null,
            'tracking_url' => $trackingInfo['url'] ?? $raw['tracking_url'] ?? null,
            'shipping_company' => $trackingInfo['company'] ?? $raw['tracking_company'] ?? null,
            'fulfilled_at' => $raw['createdAt'] ?? $raw['created_at'] ?? now()->toDateTimeString(),
            'metadata' => [
                'display_status' => $raw['displayStatus'] ?? null,
                'updated_at' => $raw['updatedAt'] ?? $raw['updated_at'] ?? null,
            ],
        ];
    }

    public function normalizeAbandonedCheckout(array $raw): array
    {
        $externalId = $this->stripGid((string) ($raw['id'] ?? ''));
        $completedAt = $raw['completedAt'] ?? null;
        $customer = $raw['customer'] ?? [];
        $lineItems = $raw['lineItems']['nodes'] ?? [];
        $items = [];

        foreach ($lineItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $items[] = [
                'external_product_id' => $this->stripGid((string) ($item['product']['id'] ?? '')),
                'product_name' => (string) ($item['title'] ?? 'Item'),
                'sku' => $item['sku'] ?? null,
                'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                'unit_price' => (float) ($item['originalUnitPriceSet']['shopMoney']['amount'] ?? $item['price']['amount'] ?? 0),
            ];
        }

        $total = (float) ($raw['totalPriceSet']['shopMoney']['amount'] ?? $raw['totalPrice']['amount'] ?? 0);
        $currency = (string) ($raw['totalPriceSet']['shopMoney']['currencyCode'] ?? $raw['totalPrice']['currencyCode'] ?? 'USD');

        return [
            'external_cart_id' => $externalId,
            'customer_email' => $customer['email'] ?? $raw['email'] ?? null,
            'customer_phone' => $customer['phone'] ?? $raw['phone'] ?? null,
            'cart_total' => $total,
            'currency' => $currency,
            'recovery_url' => $raw['abandonedCheckoutUrl'] ?? null,
            'cart_status' => $completedAt ? 'recovered' : 'abandoned',
            'abandoned_at' => $raw['createdAt'] ?? now()->toDateTimeString(),
            'recovered_at' => $completedAt,
            'items' => $items,
            'customer' => !empty($customer) ? $this->normalizeCustomer($customer) : null,
            'metadata' => [
                'updated_at' => $raw['updatedAt'] ?? null,
                'recovered_order_id' => $this->stripGid((string) ($raw['order']['id'] ?? '')),
            ],
        ];
    }
}

<?php

namespace App\Modules\Ecommerce\Services\Shopify;

use App\Modules\Ecommerce\Models\EcommerceIntegration;

class ShopifyOrderService
{
    public function __construct(
        protected ShopifyApiClient $client,
        protected ShopifyNormalizer $normalizer
    ) {}

    public function list(EcommerceIntegration $integration, array $params = []): array
    {
        $limit = min(max((int) ($params['per_page'] ?? 50), 1), 100);
        $cursor = $params['cursor'] ?? null;
        $queryFilter = !empty($params['updated_since'])
            ? 'updated_at:>=' . $params['updated_since']
            : null;

        $data = $this->client->graphql($integration, <<<'GRAPHQL'
            query GetOrders($first: Int!, $after: String, $query: String) {
                orders(first: $first, after: $after, query: $query, sortKey: UPDATED_AT, reverse: true) {
                    nodes {
                        id
                        name
                        displayFinancialStatus
                        displayFulfillmentStatus
                        cancelledAt
                        cancelReason
                        createdAt
                        updatedAt
                        subtotalPriceSet { shopMoney { amount currencyCode } }
                        totalDiscountsSet { shopMoney { amount currencyCode } }
                        totalShippingPriceSet { shopMoney { amount currencyCode } }
                        totalTaxSet { shopMoney { amount currencyCode } }
                        totalPriceSet { shopMoney { amount currencyCode } }
                        customer {
                            id
                            firstName
                            lastName
                            displayName
                            email
                            phone
                            defaultAddress { city province country zip phone }
                        }
                        lineItems(first: 50) {
                            nodes {
                                title
                                quantity
                                sku
                                originalUnitPriceSet { shopMoney { amount currencyCode } }
                                product { id }
                                variant { id }
                            }
                        }
                        transactions(first: 10) {
                            id
                            kind
                            status
                            gateway
                            formattedGateway
                            amountSet { shopMoney { amount currencyCode } }
                            createdAt
                        }
                        fulfillments(first: 10) {
                            id
                            status
                            displayStatus
                            createdAt
                            updatedAt
                            trackingInfo(first: 5) {
                                number
                                url
                                company
                            }
                        }
                    }
                    pageInfo {
                        hasNextPage
                        endCursor
                    }
                }
            }
        GRAPHQL, [
            'first' => $limit,
            'after' => $cursor,
            'query' => $queryFilter,
        ]);

        $conn = $data['orders'] ?? [];
        $pageInfo = $conn['pageInfo'] ?? [];

        return [
            'data' => $conn['nodes'] ?? [],
            'pagination' => [
                'hasNextPage' => (bool) ($pageInfo['hasNextPage'] ?? false),
                'endCursor' => $pageInfo['endCursor'] ?? null,
                'totalPages' => !empty($pageInfo['hasNextPage']) ? 2 : 1,
            ],
        ];
    }

    public function details(EcommerceIntegration $integration, string $externalOrderId): array
    {
        $gid = $this->normalizer->toGid('Order', $externalOrderId);
        $data = $this->client->graphql($integration, <<<'GRAPHQL'
            query GetOrder($id: ID!) {
                order(id: $id) {
                    id
                    name
                    displayFinancialStatus
                    displayFulfillmentStatus
                    cancelledAt
                    cancelReason
                    createdAt
                    updatedAt
                    subtotalPriceSet { shopMoney { amount currencyCode } }
                    totalDiscountsSet { shopMoney { amount currencyCode } }
                    totalShippingPriceSet { shopMoney { amount currencyCode } }
                    totalTaxSet { shopMoney { amount currencyCode } }
                    totalPriceSet { shopMoney { amount currencyCode } }
                    customer { id firstName lastName displayName email phone }
                    lineItems(first: 50) {
                        nodes {
                            title
                            quantity
                            sku
                            originalUnitPriceSet { shopMoney { amount currencyCode } }
                            product { id }
                            variant { id }
                        }
                    }
                }
            }
        GRAPHQL, ['id' => $gid]);

        return $data['order'] ?? [];
    }
}

<?php

namespace App\Modules\Ecommerce\Services\Shopify;

use App\Modules\Ecommerce\Models\EcommerceIntegration;

class ShopifyCustomerService
{
    public function __construct(protected ShopifyApiClient $client) {}

    public function list(EcommerceIntegration $integration, array $params = []): array
    {
        $limit = min(max((int) ($params['per_page'] ?? 50), 1), 100);
        $cursor = $params['cursor'] ?? null;
        $queryFilter = !empty($params['updated_since'])
            ? 'updated_at:>=' . $params['updated_since']
            : null;

        $data = $this->client->graphql($integration, <<<'GRAPHQL'
            query GetCustomers($first: Int!, $after: String, $query: String) {
                customers(first: $first, after: $after, query: $query) {
                    nodes {
                        id
                        firstName
                        lastName
                        displayName
                        email
                        phone
                        numberOfOrders
                        amountSpent {
                            amount
                            currencyCode
                        }
                        defaultAddress {
                            address1
                            city
                            province
                            country
                            zip
                            phone
                        }
                        emailMarketingConsent {
                            marketingState
                        }
                        tags
                        createdAt
                        updatedAt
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

        $conn = $data['customers'] ?? [];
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
}

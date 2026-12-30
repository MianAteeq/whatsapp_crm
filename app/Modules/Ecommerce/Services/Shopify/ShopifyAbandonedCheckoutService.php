<?php

namespace App\Modules\Ecommerce\Services\Shopify;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use RuntimeException;

class ShopifyAbandonedCheckoutService
{
    public function __construct(protected ShopifyApiClient $client) {}

    public function hasRequiredCapability(EcommerceIntegration $integration): bool
    {
        $scopes = $integration->scopes ?? [];
        return in_array('read_orders', $scopes, true);
    }

    public function list(EcommerceIntegration $integration, array $params = []): array
    {
        if (!$this->hasRequiredCapability($integration)) {
            throw new RuntimeException('Shopify abandonedCheckouts requires read_orders scope.');
        }

        $limit = min(max((int) ($params['per_page'] ?? 50), 1), 100);
        $cursor = $params['cursor'] ?? null;

        try {
            $data = $this->client->graphql($integration, <<<'GRAPHQL'
                query GetAbandonedCheckouts($first: Int!, $after: String) {
                    abandonedCheckouts(first: $first, after: $after) {
                        nodes {
                            id
                            createdAt
                            updatedAt
                            completedAt
                            abandonedCheckoutUrl
                            customer {
                                id
                                firstName
                                lastName
                                displayName
                                email
                                phone
                            }
                            lineItems(first: 20) {
                                nodes {
                                    title
                                    quantity
                                    sku
                                    originalUnitPriceSet {
                                        shopMoney { amount currencyCode }
                                    }
                                    product { id }
                                }
                            }
                            totalPriceSet {
                                shopMoney { amount currencyCode }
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
            ]);
        } catch (RuntimeException $e) {
            if (str_contains(strtolower($e->getMessage()), 'permission denied') || str_contains(strtolower($e->getMessage()), 'protected')) {
                throw new RuntimeException(
                    'Shopify abandonedCheckouts requires manage_abandoned_checkouts merchant permission and Protected Customer Data approval in Shopify Dev Dashboard.'
                );
            }
            throw $e;
        }

        $conn = $data['abandonedCheckouts'] ?? [];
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

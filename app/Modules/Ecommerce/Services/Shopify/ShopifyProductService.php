<?php

namespace App\Modules\Ecommerce\Services\Shopify;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceProduct;
use App\Services\Workflow\WorkflowTriggerManager;
use Throwable;

class ShopifyProductService
{
    public function __construct(
        protected ShopifyApiClient $client,
        protected ShopifyNormalizer $normalizer,
        protected WorkflowTriggerManager $triggers
    ) {}

    public function list(EcommerceIntegration $integration, array $params = []): array
    {
        $limit = min(max((int) ($params['per_page'] ?? 50), 1), 100);
        $cursor = $params['cursor'] ?? null;

        $data = $this->client->graphql($integration, <<<'GRAPHQL'
            query GetProducts($first: Int!, $after: String) {
                products(first: $first, after: $after, sortKey: UPDATED_AT, reverse: true) {
                    nodes {
                        id
                        title
                        descriptionHtml
                        status
                        handle
                        vendor
                        productType
                        tags
                        totalInventory
                        createdAt
                        updatedAt
                        featuredMedia {
                            preview {
                                image { url }
                            }
                        }
                        variants(first: 50) {
                            nodes {
                                id
                                title
                                sku
                                price
                                inventoryQuantity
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
        ]);

        $conn = $data['products'] ?? [];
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

    public function sync(EcommerceIntegration $integration): array
    {
        $cursor = null;
        $created = 0;
        $updated = 0;
        $currency = (string) ($integration->settings['currency'] ?? 'USD');

        do {
            $resp = $this->list($integration, ['cursor' => $cursor, 'per_page' => 50]);
            foreach ($resp['data'] as $raw) {
                $norm = $this->normalizer->normalizeProduct($raw);
                if (empty($norm['external_product_id'])) {
                    continue;
                }
                $norm['currency'] = $currency;
                $res = $this->upsertNormalized($integration, $norm);
                $res['created'] ? $created++ : $updated++;
            }
            $cursor = !empty($resp['pagination']['hasNextPage']) ? ($resp['pagination']['endCursor'] ?? null) : null;
        } while ($cursor);

        return ['created' => $created, 'updated' => $updated];
    }

    public function upsertNormalized(EcommerceIntegration $integration, array $data): array
    {
        $existing = EcommerceProduct::withTrashed()
            ->where('integration_id', $integration->id)
            ->where('external_product_id', $data['external_product_id'])
            ->first();

        $isNew = !$existing;
        $product = EcommerceProduct::withTrashed()->updateOrCreate(
            [
                'integration_id' => $integration->id,
                'external_product_id' => $data['external_product_id'],
            ],
            [
                'tenant_id' => $integration->tenant_id,
                'title' => $data['title'] ?? 'Untitled Product',
                'description' => $data['description'] ?? null,
                'status' => $data['status'] ?? 'active',
                'handle' => $data['handle'] ?? null,
                'image_url' => $data['image_url'] ?? null,
                'variants' => $data['variants'] ?? [],
                'min_price' => $data['min_price'] ?? 0,
                'currency' => $data['currency'] ?? ($integration->settings['currency'] ?? 'USD'),
                'total_inventory' => $data['total_inventory'] ?? null,
                'metadata' => $data['metadata'] ?? [],
                'product_created_at' => $data['product_created_at'] ?? null,
                'product_updated_at' => $data['product_updated_at'] ?? null,
                'last_synced_at' => now(),
                'deleted_at' => null,
            ]
        );

        try {
            $this->triggers->fire(
                $isNew ? 'ecommerce.product.created' : 'ecommerce.product.updated',
                $integration->tenant_id,
                [
                    'provider' => 'shopify',
                    'integration_id' => $integration->id,
                    'product_id' => $product->id,
                    'external_product_id' => $product->external_product_id,
                    'title' => $product->title,
                ]
            );
        } catch (Throwable) {
            // Non-fatal
        }

        return ['product' => $product, 'created' => $isNew];
    }
}

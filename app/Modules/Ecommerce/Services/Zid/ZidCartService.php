<?php

namespace App\Modules\Ecommerce\Services\Zid;

use App\Modules\Ecommerce\Models\EcommerceIntegration;

class ZidCartService
{
    public function __construct(protected ZidApiClient $client) {}

    public function list(EcommerceIntegration $integration, array $params = []): array
    {
        $query = array_merge(['with_products' => 1], $params);
        $response = $this->client->request($integration, 'GET', '/v1/managers/store/abandoned-carts', $query);
        $rows = $response['carts'] ?? $response['abandoned_carts'] ?? $response['data'] ?? [];
        $pagination = $response['pagination'] ?? [];

        return [
            'data' => is_array($rows) ? $rows : [],
            'pagination' => [
                'totalPages' => (int) ($pagination['last_page'] ?? $pagination['total_pages'] ?? 1),
            ],
        ];
    }

    public function details(EcommerceIntegration $integration, string $cartId): array
    {
        $response = $this->client->request($integration, 'GET', "/v1/managers/store/abandoned-carts/{$cartId}");
        return $response['cart'] ?? $response['data'] ?? $response;
    }
}

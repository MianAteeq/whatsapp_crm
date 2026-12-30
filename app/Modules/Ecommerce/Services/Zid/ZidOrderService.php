<?php

namespace App\Modules\Ecommerce\Services\Zid;

use App\Modules\Ecommerce\Models\EcommerceIntegration;

class ZidOrderService
{
    public function __construct(protected ZidApiClient $client) {}

    public function list(EcommerceIntegration $integration, array $params = []): array
    {
        $response = $this->client->request($integration, 'GET', '/v1/managers/store/orders', $params);
        $rows = $response['orders'] ?? $response['data'] ?? [];
        $pagination = $response['pagination'] ?? [];

        return [
            'data' => is_array($rows) ? $rows : [],
            'pagination' => [
                'totalPages' => (int) ($pagination['last_page'] ?? $pagination['total_pages'] ?? 1),
            ],
        ];
    }

    public function details(EcommerceIntegration $integration, string $externalOrderId): array
    {
        $response = $this->client->request($integration, 'GET', "/v1/managers/store/orders/{$externalOrderId}/view");
        return $response['order'] ?? $response['data'] ?? $response;
    }
}

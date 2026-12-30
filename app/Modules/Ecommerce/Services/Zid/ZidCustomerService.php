<?php

namespace App\Modules\Ecommerce\Services\Zid;

use App\Modules\Ecommerce\Models\EcommerceIntegration;

class ZidCustomerService
{
    public function __construct(protected ZidApiClient $client) {}

    public function list(EcommerceIntegration $integration, array $params = []): array
    {
        $response = $this->client->request($integration, 'GET', '/v1/managers/store/customers/', $params);
        $rows = $response['customers'] ?? $response['data'] ?? [];
        $pagination = $response['pagination'] ?? [];

        return [
            'data' => is_array($rows) ? $rows : [],
            'pagination' => [
                'totalPages' => (int) ($pagination['last_page'] ?? $pagination['total_pages'] ?? 1),
            ],
        ];
    }
}

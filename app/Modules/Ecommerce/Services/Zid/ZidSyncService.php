<?php

namespace App\Modules\Ecommerce\Services\Zid;

use App\Modules\Ecommerce\Jobs\SyncEcommerceIntegrationJob;
use App\Modules\Ecommerce\Models\EcommerceIntegration;

class ZidSyncService
{
    public function __construct(protected ZidWebhookService $webhooks) {}

    public function dispatchFullSync(EcommerceIntegration $integration, string $syncType = 'initial'): void
    {
        SyncEcommerceIntegrationJob::dispatch($integration->id, 'all', $syncType);
    }

    public function setupWebhooks(EcommerceIntegration $integration, string $webhookUrl): array
    {
        $result = $this->webhooks->registerStoreWebhooks($integration, $webhookUrl);

        $integration->update([
            'settings' => array_merge($integration->settings ?? [], [
                'webhooks_registered_at' => now()->toIso8601String(),
                'webhook_url' => $webhookUrl,
            ]),
        ]);

        return $result;
    }

    public function checkHealth(EcommerceIntegration $integration): array
    {
        $broken = $this->webhooks->listBrokenWebhooks($integration);
        $brokenList = $broken['webhooks'] ?? $broken['data'] ?? [];

        return [
            'healthy' => empty($brokenList),
            'broken_count' => is_array($brokenList) ? count($brokenList) : 0,
            'broken_webhooks' => $brokenList,
        ];
    }

    public function recoverBroken(EcommerceIntegration $integration): array
    {
        return $this->webhooks->recoverBrokenWebhooks($integration);
    }
}

<?php

namespace App\Jobs;

use App\Services\Social\TikTokLeadGenService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class TikTokLeadSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120, 300];

    public function __construct(
        public int $tenantId,
        public string $syncType = 'scheduled',
    ) {}

    public function handle(TikTokLeadGenService $leadGen): void
    {
        $result = $leadGen->syncAllForTenant($this->tenantId, $this->syncType);

        if (!empty($result['errors'])) {
            Log::warning('[TikTokLeadSyncJob] Partial sync errors', [
                'tenant_id' => $this->tenantId,
                'errors' => $result['errors'],
            ]);
        }
    }
}

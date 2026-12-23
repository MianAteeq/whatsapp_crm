<?php

namespace App\Console\Commands;

use App\Jobs\TikTokLeadSyncJob;
use App\Models\TikTokBusinessConnection;
use Illuminate\Console\Command;

class SyncTikTokLeadsCommand extends Command
{
    protected $signature = 'tiktok:sync-leads {--tenant= : Sync only a specific tenant ID} {--sync : Run synchronously instead of dispatching queue jobs}';

    protected $description = 'Synchronizes TikTok Instant Form leads for all connected Advertiser tenants';

    public function handle(): int
    {
        $query = TikTokBusinessConnection::where('connection_type', 'advertiser')
            ->whereNotNull('access_token')
            ->select('tenant_id')
            ->distinct();

        if ($tenantId = $this->option('tenant')) {
            $query->where('tenant_id', (int) $tenantId);
        }

        $tenantIds = $query->pluck('tenant_id');
        foreach ($tenantIds as $tid) {
            if ($this->option('sync')) {
                TikTokLeadSyncJob::dispatchSync((int) $tid, 'scheduled');
            } else {
                TikTokLeadSyncJob::dispatch((int) $tid, 'scheduled');
            }
        }

        $this->info("Dispatched TikTok lead sync for {$tenantIds->count()} tenant(s).");
        return self::SUCCESS;
    }
}

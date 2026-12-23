<?php

namespace App\Console\Commands;

use App\Models\TikTokBusinessConnection;
use App\Services\Social\TikTokAccountsApiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SyncTikTokMetricsCommand extends Command
{
    protected $signature = 'tiktok:sync-metrics {--tenant= : Sync only a specific tenant ID}';

    protected $description = 'Automatically refreshes TikTok Business account analytics and video engagement metrics';

    public function handle(TikTokAccountsApiService $accountsApi): int
    {
        $query = TikTokBusinessConnection::where('connection_type', 'accounts_api')
            ->whereNotNull('access_token');

        if ($tenantId = $this->option('tenant')) {
            $query->where('tenant_id', (int) $tenantId);
        }

        $connections = $query->get();
        $synced = 0;

        foreach ($connections as $conn) {
            try {
                $videos = $accountsApi->listVideos($conn, null, 20);
                Cache::put("tt_posts_api_videos:{$conn->tenant_id}:{$conn->id}", $videos, now()->addMinutes(20));

                $accountsApi->syncAccountAnalytics((int) $conn->tenant_id, $conn, 30);
                $synced++;
            } catch (\Throwable $e) {
                Log::info('[SyncTikTokMetrics] Skipped connection metric sync', [
                    'connection_id' => $conn->id,
                    'tenant_id' => $conn->tenant_id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Synced TikTok metrics for {$synced}/{$connections->count()} connection(s).");
        return self::SUCCESS;
    }
}

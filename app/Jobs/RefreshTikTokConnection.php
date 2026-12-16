<?php

namespace App\Jobs;

use App\Models\TikTokConnection;
use App\Services\Social\TikTokOAuth;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RefreshTikTokConnection implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;
    public int $uniqueFor = 1200;
    public array $backoff = [60, 300];

    public function __construct(public int $tenantId, public int $connectionId) {}

    public function uniqueId(): string
    {
        return "$this->tenantId:$this->connectionId";
    }

    public function handle(TikTokOAuth $oauth): void
    {
        $connection = TikTokConnection::where('tenant_id', $this->tenantId)->find($this->connectionId);
        if (!$connection) {
            return;
        }

        try {
            $oauth->refresh($connection);
        } catch (Throwable) {
            // Never send provider exceptions or request details to failed-job storage.
            throw new \RuntimeException('TikTok refresh failed.');
        }
    }
}

<?php

namespace App\Jobs;

use App\Models\SnapchatConnection;
use App\Services\Social\SnapchatOAuth;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RefreshSnapchatConnection implements ShouldQueue, ShouldBeUnique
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

    public function handle(SnapchatOAuth $oauth): void
    {
        $connection = SnapchatConnection::where('tenant_id', $this->tenantId)->find($this->connectionId);
        if (!$connection) {
            return;
        }

        try {
            $oauth->refresh($connection);
        } catch (Throwable) {
            // Never send provider exceptions or request details to failed-job storage.
            throw new \RuntimeException('Snapchat refresh failed.');
        }
    }
}

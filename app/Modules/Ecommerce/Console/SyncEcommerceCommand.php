<?php

namespace App\Modules\Ecommerce\Console;

use App\Modules\Ecommerce\Jobs\SyncEcommerceIntegrationJob;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use Illuminate\Console\Command;

class SyncEcommerceCommand extends Command
{
    protected $signature = 'ecommerce:sync-incremental';
    protected $description = 'Queue incremental synchronization for all connected e-commerce stores';

    public function handle(): int
    {
        $integrations = EcommerceIntegration::where('connection_status', EcommerceIntegration::STATUS_CONNECTED)
            ->get();

        $count = 0;
        foreach ($integrations as $integration) {
            if (($integration->settings['auto_sync'] ?? true) === false) {
                continue;
            }
            SyncEcommerceIntegrationJob::dispatch($integration->id, 'all', 'scheduled');
            $count++;
        }

        $this->info("Queued incremental sync for {$count} connected store(s).");
        return self::SUCCESS;
    }
}

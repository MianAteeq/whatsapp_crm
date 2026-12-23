<?php

namespace App\Console\Commands;

use App\Models\TikTokBusinessConnection;
use App\Services\Social\TikTokLeadGenService;
use Illuminate\Console\Command;

class DiagnoseTikTokLeadsCommand extends Command
{
    protected $signature = 'tiktok:diagnose-leads {--tenant= : Tenant ID} {--connection= : Advertiser connection ID}';

    protected $description = 'Runs live 10-point TikTok Lead Generation API diagnostics without logging tokens or PII';

    public function handle(TikTokLeadGenService $leadGen): int
    {
        $tenantId = $this->option('tenant') ? (int) $this->option('tenant') : null;
        $connectionId = $this->option('connection') ? (int) $this->option('connection') : null;

        if (!$tenantId) {
            $conn = TikTokBusinessConnection::where('connection_type', 'advertiser')
                ->when($connectionId, fn ($q) => $q->where('id', $connectionId))
                ->first();
            if (!$conn) {
                $this->error('No TikTok Advertiser connection found.');
                return self::FAILURE;
            }
            $tenantId = (int) $conn->tenant_id;
            $connectionId ??= (int) $conn->id;
        }

        $report = $leadGen->diagnoseLeadPipeline($tenantId, $connectionId);
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}

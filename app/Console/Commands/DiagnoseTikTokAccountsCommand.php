<?php

namespace App\Console\Commands;

use App\Models\TikTokBusinessConnection;
use App\Services\Social\TikTokAccountsApiService;
use Illuminate\Console\Command;

class DiagnoseTikTokAccountsCommand extends Command
{
    protected $signature = 'tiktok:diagnose-accounts {--connection= : TikTok Accounts API connection ID}';

    protected $description = 'Inspects /tt_user/token_info/get/ and tests /business/video/list/ and /business/get/ without exposing full tokens';

    public function handle(TikTokAccountsApiService $accountsApi): int
    {
        $connId = $this->option('connection') ? (int) $this->option('connection') : null;
        $connection = TikTokBusinessConnection::where('connection_type', 'accounts_api')
            ->when($connId, fn ($q) => $q->where('id', $connId))
            ->latest('id')
            ->first();

        if (!$connection) {
            $this->error('No TikTok Accounts API (accounts_api) connection found.');
            return self::FAILURE;
        }

        $report = $accountsApi->diagnoseAccountsToken($connection);
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}

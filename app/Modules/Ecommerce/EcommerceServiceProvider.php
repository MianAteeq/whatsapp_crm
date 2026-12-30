<?php

namespace App\Modules\Ecommerce;

use App\Modules\Ecommerce\Console\SyncEcommerceCommand;
use App\Modules\Ecommerce\Providers\SallaProvider;
use App\Modules\Ecommerce\Providers\ShopifyProvider;
use App\Modules\Ecommerce\Providers\ZidProvider;
use App\Modules\Ecommerce\Services\EcommerceProviderManager;
use Illuminate\Support\ServiceProvider;

class EcommerceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SallaProvider::class);
        $this->app->singleton(ZidProvider::class);
        $this->app->singleton(ShopifyProvider::class);
        $this->app->singleton(EcommerceProviderManager::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/Routes/api.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncEcommerceCommand::class,
            ]);
        }
    }
}

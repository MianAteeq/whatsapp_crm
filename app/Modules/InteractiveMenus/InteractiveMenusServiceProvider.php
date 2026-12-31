<?php

namespace App\Modules\InteractiveMenus;

use App\Modules\InteractiveMenus\Services\InteractiveMenuEngine;
use Illuminate\Support\ServiceProvider;

class InteractiveMenusServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(InteractiveMenuEngine::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/Routes/api.php');
    }
}

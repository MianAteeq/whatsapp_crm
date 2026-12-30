<?php

use App\Modules\Ecommerce\Controllers\AddonController;
use App\Modules\Ecommerce\Controllers\AdminEcommerceController;
use App\Modules\Ecommerce\Controllers\DataController;
use App\Modules\Ecommerce\Controllers\IntegrationController;
use App\Modules\Ecommerce\Controllers\OAuthController;
use App\Modules\Ecommerce\Webhooks\SallaWebhookController;
use App\Modules\Ecommerce\Webhooks\ShopifyWebhookController;
use App\Modules\Ecommerce\Webhooks\ZidWebhookController;
use Illuminate\Support\Facades\Route;

$registerEcommerceRoutes = function (string $prefix) {
    Route::prefix($prefix)->middleware('api')->group(function () {
        // Public OAuth Install & Callback
        Route::get('/oauth/{provider}/install', [OAuthController::class, 'install']);
        Route::get('/oauth/{provider}/callback', [OAuthController::class, 'callback']);

        // Authenticated Tenant Routes
        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/overview', [IntegrationController::class, 'overview']);
            Route::get('/marketplace', [IntegrationController::class, 'marketplace']);
            Route::get('/integrations', [IntegrationController::class, 'index']);

            Route::get('/addon', [AddonController::class, 'status']);
            Route::post('/addon/activate', [AddonController::class, 'activate'])
                ->middleware('tenant.permission:settings.manage');
            Route::post('/addon/deactivate', [AddonController::class, 'deactivate'])
                ->middleware('tenant.permission:settings.manage');

            Route::post('/oauth/{provider}/connect', [OAuthController::class, 'connect'])
                ->middleware('tenant.permission:settings.manage');
            Route::put('/integrations/{id}/settings', [IntegrationController::class, 'updateSettings'])
                ->middleware('tenant.permission:settings.manage');
            Route::post('/integrations/{id}/webhooks/register', [IntegrationController::class, 'registerWebhooks'])
                ->middleware('tenant.permission:settings.manage');
            Route::get('/integrations/{id}/webhooks/health', [IntegrationController::class, 'webhookHealth'])
                ->middleware('tenant.permission:settings.view');
            Route::post('/integrations/{id}/webhooks/recover', [IntegrationController::class, 'recoverWebhooks'])
                ->middleware('tenant.permission:settings.manage');
            Route::delete('/integrations/{id}', [IntegrationController::class, 'disconnect'])
                ->middleware('tenant.permission:settings.manage');

            Route::get('/customers', [DataController::class, 'customers']);
            Route::get('/customers/{id}', [DataController::class, 'customerShow']);
            Route::get('/orders', [DataController::class, 'orders']);
            Route::get('/orders/{id}', [DataController::class, 'orderShow']);
            Route::get('/products', [DataController::class, 'products']);
            Route::get('/fulfillments', [DataController::class, 'fulfillments']);
            Route::get('/payments', [DataController::class, 'payments']);
            Route::get('/abandoned-carts', [DataController::class, 'abandonedCarts']);
            Route::post('/abandoned-carts/{id}/recover', [DataController::class, 'triggerCartRecovery'])
                ->middleware('tenant.permission:messages.send');

            Route::post('/integrations/{integrationId}/sync', [DataController::class, 'triggerSync'])
                ->middleware('tenant.permission:settings.manage');
            Route::get('/sync-logs', [DataController::class, 'syncLogs']);
            Route::get('/webhook-logs', [DataController::class, 'webhookLogs']);
            Route::post('/webhook-logs/{id}/retry', [DataController::class, 'retryWebhook'])
                ->middleware('tenant.permission:settings.manage');
        });
    });
};

// Public Salla, Zid & Shopify Webhooks
Route::post('/api/webhooks/ecommerce/salla', [SallaWebhookController::class, 'handle'])
    ->middleware(['api', 'throttle:120,1']);
Route::post('/api/v1/ecommerce/webhooks/zid', [ZidWebhookController::class, 'handle'])
    ->middleware(['api', 'throttle:120,1']);
Route::post('/api/webhooks/ecommerce/zid', [ZidWebhookController::class, 'handle'])
    ->middleware(['api', 'throttle:120,1']);
Route::post('/api/v1/ecommerce/webhooks/shopify', [ShopifyWebhookController::class, 'handle'])
    ->middleware(['api', 'throttle:120,1']);
Route::post('/api/webhooks/ecommerce/shopify', [ShopifyWebhookController::class, 'handle'])
    ->middleware(['api', 'throttle:120,1']);

// Support both /api/ecommerce/* (used by frontend apiClient) and /api/v1/ecommerce/*
$registerEcommerceRoutes('api/ecommerce');
$registerEcommerceRoutes('api/v1/ecommerce');

// Superadmin E-commerce Management Routes
Route::middleware(['api', 'auth:sanctum', 'superadmin'])->prefix('api/admin/ecommerce')->group(function () {
    Route::get('/overview', [AdminEcommerceController::class, 'overview']);
    Route::get('/integrations', [AdminEcommerceController::class, 'integrations']);
    Route::get('/sync-logs', [AdminEcommerceController::class, 'syncLogs']);
    Route::get('/webhook-logs', [AdminEcommerceController::class, 'webhookLogs']);
    Route::post('/integrations/{integrationId}/retry-sync', [AdminEcommerceController::class, 'retrySync']);
    Route::post('/integrations/{integrationId}/suspend', [AdminEcommerceController::class, 'suspendIntegration']);
    Route::get('/subscriptions', [AdminEcommerceController::class, 'subscriptions']);
    Route::put('/subscriptions/{tenantId}', [AdminEcommerceController::class, 'updateSubscription']);
});

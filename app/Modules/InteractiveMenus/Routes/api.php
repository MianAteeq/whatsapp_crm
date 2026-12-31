<?php

use App\Modules\InteractiveMenus\Controllers\InteractiveMenuController;
use Illuminate\Support\Facades\Route;

$registerMenuRoutes = function (string $prefix) {
    Route::prefix($prefix)->middleware(['api', 'auth:sanctum'])->group(function () {
        Route::get('/', [InteractiveMenuController::class, 'index']);
        Route::post('/', [InteractiveMenuController::class, 'store']);
        Route::post('/ai-generate', [InteractiveMenuController::class, 'generateWithAi']);
        Route::get('/analytics', [InteractiveMenuController::class, 'analytics']);
        Route::get('/categories', [InteractiveMenuController::class, 'categories']);
        Route::post('/categories', [InteractiveMenuController::class, 'storeCategory']);
        Route::delete('/categories/{id}', [InteractiveMenuController::class, 'destroyCategory']);
        Route::get('/{id}', [InteractiveMenuController::class, 'show']);
        Route::put('/{id}', [InteractiveMenuController::class, 'update']);
        Route::delete('/{id}', [InteractiveMenuController::class, 'destroy']);
        Route::post('/{id}/duplicate', [InteractiveMenuController::class, 'duplicate']);
        Route::patch('/{id}/status', [InteractiveMenuController::class, 'toggleStatus']);
    });
};

$registerMenuRoutes('api/whatsapp/menus');
$registerMenuRoutes('api/v1/whatsapp/menus');

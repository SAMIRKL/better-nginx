<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\REST\V1\Dashboard\AuthController;
use App\Http\Controllers\API\REST\V1\Dashboard\NginxController;
use App\Http\Controllers\API\REST\V1\Dashboard\SearchController;
use App\Http\Controllers\API\REST\V1\Dashboard\SystemController;
use App\Http\Controllers\API\REST\V1\Dashboard\DiscoveryController;
use App\Http\Controllers\API\REST\V1\Dashboard\OperationController;
use App\Http\Controllers\API\REST\V1\Dashboard\ConfigurationFileController;

Route::prefix('/v1')->group(function () {

    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::put('/auth/profile', [AuthController::class, 'updateProfile']);
        Route::put('/auth/password', [AuthController::class, 'updatePassword']);

        Route::get('/system/health', [SystemController::class, 'health']);
        Route::get('/system/info', [SystemController::class, 'info']);
        Route::get('/system/ports', [SystemController::class, 'ports']);

        Route::get('/search', [SearchController::class, 'index']);

        Route::get('/operations', [OperationController::class, 'index']);
        Route::get('/operations/{operation}', [OperationController::class, 'show']);

        Route::get('/discovery', [DiscoveryController::class, 'index']);
        Route::get('/discovery/latest', [DiscoveryController::class, 'latest']);
        Route::get('/discovery/servers', [DiscoveryController::class, 'servers']);
        Route::get('/discovery/{discoveryRun}', [DiscoveryController::class, 'show'])->whereNumber('discoveryRun');
        Route::post('/discovery/run', [DiscoveryController::class, 'run'])->middleware('throttle:system-actions');
        Route::post('/discovery/import', [DiscoveryController::class, 'import'])->middleware('throttle:system-actions');

        Route::get('/config/files', [ConfigurationFileController::class, 'index']);
        Route::get('/config/files/{configurationFile}', [ConfigurationFileController::class, 'show']);

        Route::get('/nginx/status', [NginxController::class, 'status']);
        Route::post('/nginx/test', [NginxController::class, 'test'])->middleware('throttle:system-actions');
        Route::post('/nginx/{action}', [NginxController::class, 'control'])
            ->whereIn('action', ['start', 'stop', 'reload', 'restart'])
            ->middleware('throttle:system-actions');
    });
});

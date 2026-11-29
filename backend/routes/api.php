<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\REST\V1\Dashboard\AuthController;

Route::prefix('/v1')->group(function () {

    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::put('/auth/profile', [AuthController::class, 'updateProfile']);
        Route::put('/auth/password', [AuthController::class, 'updatePassword']);
    });
});

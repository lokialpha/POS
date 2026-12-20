<?php

use App\Http\Controllers\Platform\LoginController;
use App\Http\Controllers\Platform\TenantController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\RegisterController;
use App\Http\Controllers\AccountController;

Route::post('/v1/platform/login', [LoginController::class, 'store']);

Route::middleware('identity')->group(function () {
    Route::post('/v1/platform/password', [AccountController::class, 'password']);
    Route::get('/v1/platform/register', [RegisterController::class, 'index']);
    Route::get('/v1/platform/sales', [RegisterController::class, 'history']);
    Route::get('/v1/platform/products/photo', [RegisterController::class, 'photo']);
    Route::post('/v1/platform/products', [RegisterController::class, 'product']);
    Route::post('/v1/platform/manage', [RegisterController::class, 'manage']);
    Route::post('/v1/platform/logout', [LoginController::class, 'destroy']);
    Route::get('/v1/platform/tenants', [TenantController::class, 'index'])->name('platform.tenants.index');
});

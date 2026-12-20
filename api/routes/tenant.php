<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\MembershipController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\MeController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\RegisterController;
use App\Http\Controllers\AccountController;

Route::post('/v1/login', [LoginController::class, 'store']);

Route::middleware('identity')->group(function () {
    Route::post('/v1/password', [AccountController::class, 'password']);
    Route::get('/v1/register', [RegisterController::class, 'index']);
    Route::get('/v1/sales', [RegisterController::class, 'history']);
    Route::get('/v1/sales/lookup', [RegisterController::class, 'lookup']);
    Route::post('/v1/accounts', [RegisterController::class, 'accountsWrite']);
    Route::get('/v1/report', [RegisterController::class, 'report']);
    Route::get('/v1/closing', [RegisterController::class, 'closing']);
    Route::post('/v1/closing', [RegisterController::class, 'saveClosing']);
    Route::post('/v1/suppliers', [RegisterController::class, 'supplier']);
    Route::post('/v1/purchases', [RegisterController::class, 'receive']);
    Route::post('/v1/purchase-returns', [RegisterController::class, 'purchaseReturn']);
    Route::post('/v1/transfers', [RegisterController::class, 'transferStock']);
    Route::post('/v1/opening-costs', [RegisterController::class, 'openingCost']);
    Route::post('/v1/shifts', [RegisterController::class, 'saveShift']);
    Route::get('/v1/products/photo', [RegisterController::class, 'photo']);
    Route::post('/v1/products', [RegisterController::class, 'product']);
    Route::post('/v1/staff', [AccountController::class, 'staff']);
    Route::post('/v1/settings', [RegisterController::class, 'settings']);
    Route::post('/v1/manage', [RegisterController::class, 'manage']);
    Route::post('/v1/sales', [RegisterController::class, 'sell']);
    Route::post('/v1/logout', [LoginController::class, 'destroy']);
    Route::post('/v1/membership', [MembershipController::class, 'select']);
    Route::get('/v1/me', [MeController::class, 'show']);
    Route::get('/v1/branches', [BranchController::class, 'index']);
});

<?php

use App\Http\Controllers\Internal\CredentialController;
use Illuminate\Support\Facades\Route;

Route::post('/internal/verify', [CredentialController::class, 'verify']);

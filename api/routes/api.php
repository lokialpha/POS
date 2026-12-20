<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

Route::get('/v1/health', function () {
    try {
        DB::select('select 1');
    } catch (\Throwable $exception) {
        Log::warning('Database health check failed.', [
            'exception' => $exception::class,
        ]);

        return response()->json(['status' => 'unavailable'], 503);
    }

    return response()->json(['status' => 'ok']);
});

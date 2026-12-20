<?php

use App\Http\Middleware\EstablishIdentityContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            $role = (string) env('APP_ROLE', 'tenant');
            $routes = (string) env('TEST_ROUTES', $role);

            Route::middleware('api')->prefix('api')->group(function () use ($routes) {
                if ($routes === 'tenant' || $routes === 'test') {
                    require base_path('routes/tenant.php');
                }
                if ($routes === 'login') {
                    require base_path('routes/login.php');
                }
                if ($routes === 'platform') {
                    require base_path('routes/platform.php');
                }
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->alias([
            'identity' => EstablishIdentityContext::class,
        ]);
        $middleware->validateCsrfTokens(except: [
            'api/internal/verify',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

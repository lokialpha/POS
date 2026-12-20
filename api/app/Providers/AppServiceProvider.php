<?php

namespace App\Providers;

use App\Auth\ContextAwareUserProvider;
use App\Support\ConnectionGuard;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Auth::provider('context', function ($app, array $config) {
            return new ContextAwareUserProvider($app['hash'], $config['model']);
        });

        $role = (string) config('app.role');
        if (in_array($role, ['tenant', 'login', 'platform', 'migrate'], true)) {
            Event::listen(function (ConnectionEstablished $event) use ($role) {
                ConnectionGuard::assertAllowed($role, (string) $event->connectionName);
            });
        }
    }
}

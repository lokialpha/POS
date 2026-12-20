<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;

return [

    /*
    | Local browsers must use 127.0.0.1 for the apps and the API.
    | localhost and 127.0.0.1 are different sites, so a Lax session cookie
    | set by one is not sent to the other.
    */
    'stateful' => explode(',', env(
        'SANCTUM_STATEFUL_DOMAINS',
        env('APP_ROLE') === 'platform' ? '127.0.0.1:3100,127.0.0.1:18081' : '127.0.0.1:3101,127.0.0.1:18080',
    )),

    'guard' => ['web'],

    'expiration' => null,

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    'middleware' => [
        // Session authentication runs after EstablishIdentityContext, not before it.
        'authenticate_session' => null,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];

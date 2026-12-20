<?php

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => match (env('APP_ROLE', 'tenant')) {
        'platform' => ['http://127.0.0.1:3100'],
        'tenant' => ['http://127.0.0.1:3101'],
        default => [],
    },

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];

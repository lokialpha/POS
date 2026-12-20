<?php

return [

    'audience' => env('LOGIN_AUDIENCE', 'tenant'),

    'service_url' => env('LOGIN_SERVICE_URL'),

    'request_private_file' => env('LOGIN_REQUEST_PRIVATE_FILE'),

    'response_public_file' => env('LOGIN_RESPONSE_PUBLIC_FILE'),

    'response_public_previous_file' => env('LOGIN_RESPONSE_PUBLIC_PREVIOUS_FILE'),

    'response_private_file' => env('LOGIN_RESPONSE_PRIVATE_FILE'),

    'request_tenant_public_file' => env('LOGIN_REQUEST_TENANT_PUBLIC_FILE'),

    'request_tenant_public_previous_file' => env('LOGIN_REQUEST_TENANT_PUBLIC_PREVIOUS_FILE'),

    'request_platform_public_file' => env('LOGIN_REQUEST_PLATFORM_PUBLIC_FILE'),

    'request_platform_public_previous_file' => env('LOGIN_REQUEST_PLATFORM_PUBLIC_PREVIOUS_FILE'),

];

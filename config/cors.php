<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS)
    |--------------------------------------------------------------------------
    |
    | The SPA and the Capacitor shell are served same-origin (axios uses
    | relative /api/* URLs), so no legitimate cross-origin browser caller
    | exists. Default = deny: no Access-Control-Allow-Origin is emitted and
    | preflights get nothing to authorize. If a real cross-origin consumer
    | ever appears (public API, external dashboard), list its exact origins
    | in CORS_ALLOWED_ORIGINS — comma-separated, no wildcards:
    |
    |   CORS_ALLOWED_ORIGINS="https://app.example.com,https://admin.example.com"
    |
    | supports_credentials stays false so the session cookie can never ride
    | a cross-origin request (that's the CSRF wall doing its job).
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];

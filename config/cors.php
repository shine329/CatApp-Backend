<?php

/*
 * The console (Angular) calls the API from its own origin with credentials
 * (session cookie + XSRF). The mobile app does not use CORS.
 */
return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_filter(explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:4360,http://127.0.0.1:4360'))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['X-Request-Id', 'Idempotent-Replayed', 'Retry-After'],
    'max_age' => 600,
    'supports_credentials' => true,
];

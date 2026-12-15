<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Restricted by default for a native mobile API backend. Configure explicit
    | comma-separated browser origins via CORS_ALLOWED_ORIGINS if needed.
    |
    */

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'Idempotency-Key', 'X-Client-Capabilities', 'X-Client-Schema-Version', 'X-Requested-With'],

    'exposed_headers' => ['Idempotent-Replayed', 'Retry-After', 'X-Contains-Observation-Only-Updates', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-Request-Id', 'X-Required-Client-Capabilities'],

    'max_age' => 600,

    'supports_credentials' => false,

];

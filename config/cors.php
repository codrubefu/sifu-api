<?php

return [
    'paths' => [
        'api/*',
        'docs',
        'api/documentation',
        'storage/api-docs/*',
        'sanctum/csrf-cookie',
    ],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map(
        static fn (string $origin): string => trim($origin),
        explode(',', (string) env(
            'CORS_ALLOWED_ORIGINS',
            'https://manager.befu.ro,https://uur.spa360.ro,https://uur.spa360lro'
        ))
    ))),

    // Tenant frontends live on variable subdomains (e.g. https://hong-ha.sifu.ro),
    // so they are matched by regex. Comma-separated PCRE patterns, anchored.
    'allowed_origins_patterns' => array_values(array_filter(array_map(
        static fn (string $pattern): string => trim($pattern),
        explode(',', (string) env(
            'CORS_ALLOWED_ORIGIN_PATTERNS',
            '#^https://([a-z0-9-]+\\.)*sifu\\.ro$#'
        ))
    ))),

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,
];
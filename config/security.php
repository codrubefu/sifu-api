<?php

return [
    'tokens' => [
        'expiration_minutes' => (int) env('BEARER_TOKEN_EXPIRATION_MINUTES', 10080),
        'password_setup_expiration_minutes' => (int) env('PASSWORD_SETUP_TOKEN_EXPIRATION_MINUTES', 1440),
    ],

    'rate_limits' => [
        'login_per_minute' => (int) env('RATE_LIMIT_LOGIN_PER_MINUTE', 5),
        // Failed logins per account (organization + e-mail) per hour, any IP.
        'login_per_account_per_hour' => (int) env('RATE_LIMIT_LOGIN_PER_ACCOUNT_PER_HOUR', 20),
        'callbacks_per_minute' => (int) env('RATE_LIMIT_CALLBACKS_PER_MINUTE', 60),
        'expensive_per_minute' => (int) env('RATE_LIMIT_EXPENSIVE_PER_MINUTE', 10),
        'password_reset_per_minute' => (int) env('RATE_LIMIT_PASSWORD_RESET_PER_MINUTE', 5),
        'password_reset_per_ip_per_hour' => (int) env('RATE_LIMIT_PASSWORD_RESET_PER_IP_PER_HOUR', 60),
        'reports_per_minute' => (int) env('RATE_LIMIT_REPORTS_PER_MINUTE', 60),
        'public_lookup_per_minute' => (int) env('RATE_LIMIT_PUBLIC_LOOKUP_PER_MINUTE', 60),
    ],

    // The beneficiary can independently tune operator and administrator policy.
    'passwords' => [
        'operator' => [
            'min' => (int) env('OPERATOR_PASSWORD_MIN_LENGTH', 8),
            'letters' => env('OPERATOR_PASSWORD_LETTERS', false),
            'mixed_case' => env('OPERATOR_PASSWORD_MIXED_CASE', true),
            'numbers' => env('OPERATOR_PASSWORD_NUMBERS', true),
            'symbols' => env('OPERATOR_PASSWORD_SYMBOLS', false),
        ],
        'administrator' => [
            'min' => (int) env('ADMIN_PASSWORD_MIN_LENGTH', 8),
            'letters' => env('ADMIN_PASSWORD_LETTERS', false),
            'mixed_case' => env('ADMIN_PASSWORD_MIXED_CASE', true),
            'numbers' => env('ADMIN_PASSWORD_NUMBERS', true),
            'symbols' => env('ADMIN_PASSWORD_SYMBOLS', false),
        ],
    ],

    // Organization SMTP settings may only point to public hosts (SSRF protection).
    // Enable only for local development with an internal mail catcher.
    'smtp' => [
        'allow_private_hosts' => env('SMTP_ALLOW_PRIVATE_HOSTS', false),
    ],

    // Swagger UI and the OpenAPI JSON. Disabled by default in production.
    'api_docs' => [
        'enabled' => env('API_DOCS_ENABLED', env('APP_ENV', 'production') !== 'production'),
    ],
];

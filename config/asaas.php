<?php

return [
    'environment' => env('ASAAS_ENVIRONMENT', 'sandbox'),
    'production_enabled' => env('ASAAS_PRODUCTION_ENABLED', false),
    'sandbox' => [
        'key' => env('ASAAS_SANDBOX_API_KEY'),
        'webhook_token' => env('ASAAS_SANDBOX_WEBHOOK_TOKEN'),
        'national_portal_confirmed' => env('ASAAS_SANDBOX_NATIONAL_PORTAL_CONFIRMED', false),
    ],
    'production' => [
        'key' => env('ASAAS_PRODUCTION_API_KEY'),
        'webhook_token' => env('ASAAS_PRODUCTION_WEBHOOK_TOKEN'),
        'national_portal_confirmed' => env('ASAAS_PRODUCTION_NATIONAL_PORTAL_CONFIRMED', false),
    ],
];

<?php

return [
    'is_sandbox' => (bool) env('SHOPEE_SANDBOX', true),

    'partner_id' => env('SHOPEE_PARTNER_ID'),

    'partner_key' => env('SHOPEE_PARTNER_KEY'),

    'api_base_url' => env('SHOPEE_API_BASE_URL') ?: (
        env('SHOPEE_SANDBOX', true)
            ? 'https://openplatform.sandbox.test-stable.shopee.sg'
            : 'https://partner.shopeemobile.com'
    ),

    'auth_base_url' => env('SHOPEE_AUTH_BASE_URL') ?: (
        env('SHOPEE_SANDBOX', true)
            ? 'https://partner.test-stable.shopeemobile.com'
            : 'https://partner.shopeemobile.com'
    ),

    'redirect_uri' => env('SHOPEE_REDIRECT_URI', env('APP_URL', 'http://localhost:8000').'/api/shopee/callback'),

    'webhook_url' => env('SHOPEE_WEBHOOK_URL', env('APP_URL', 'http://localhost:8000').'/api/webhooks/shopee'),

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),

    'fee_drift_threshold_percent' => (float) env('SHOPEE_FEE_DRIFT_THRESHOLD', 0.50),

    'fee_drift_sample_size' => (int) env('SHOPEE_FEE_DRIFT_SAMPLE_SIZE', 20),
];

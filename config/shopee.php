<?php

$isSandbox = filter_var(env('SHOPEE_SANDBOX', true), FILTER_VALIDATE_BOOLEAN);
$defaultAppUrl = rtrim((string) (env('APP_URL') ?: 'http://localhost:8000'), '/');

return [
    'is_sandbox' => $isSandbox,

    'partner_id' => env('SHOPEE_PARTNER_ID') ?: null,

    'partner_key' => env('SHOPEE_PARTNER_KEY') ?: null,

    'api_base_url' => env('SHOPEE_API_BASE_URL') ?: (
        $isSandbox
            ? 'https://openplatform.sandbox.test-stable.shopee.sg'
            : 'https://partner.shopeemobile.com'
    ),

    'auth_base_url' => env('SHOPEE_AUTH_BASE_URL') ?: (
        $isSandbox
            ? 'https://partner.test-stable.shopeemobile.com'
            : 'https://partner.shopeemobile.com'
    ),

    'redirect_uri' => env('SHOPEE_REDIRECT_URI') ?: $defaultAppUrl.'/api/shopee/callback',

    'webhook_url' => env('SHOPEE_WEBHOOK_URL') ?: $defaultAppUrl.'/api/webhooks/shopee',

    'frontend_url' => env('FRONTEND_URL') ?: 'http://localhost:5173',

    'fee_drift_threshold_percent' => (float) env('SHOPEE_FEE_DRIFT_THRESHOLD', 0.50),

    'fee_drift_sample_size' => (int) env('SHOPEE_FEE_DRIFT_SAMPLE_SIZE', 20),
];

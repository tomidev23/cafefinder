<?php

return [
    'enabled' => (bool) env('SUBSCRIPTION_BILLING_ENABLED', false),
    'manual_payments_enabled' => (bool) env('SUBSCRIPTION_MANUAL_PAYMENTS_ENABLED', false),
    'manual_period_application_enabled' => (bool) env('SUBSCRIPTION_MANUAL_PERIOD_APPLICATION_ENABLED', false),
    'reconciliation_schedule_enabled' => (bool) env('PAYMENT_RECONCILIATION_SCHEDULE_ENABLED', false),
    'tax_rate_basis_points' => env('SUBSCRIPTION_TAX_RATE_BASIS_POINTS'),
    'invoice_expiration_minutes' => (int) env('SUBSCRIPTION_INVOICE_EXPIRATION_MINUTES', 60),
    'reconciliation_batch_size' => (int) env('SUBSCRIPTION_RECONCILIATION_BATCH_SIZE', 50),
    'http_timeout_seconds' => (int) env('MIDTRANS_HTTP_TIMEOUT_SECONDS', 5),
    'midtrans' => [
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'signature_secret_key' => env('MIDTRANS_SIGNATURE_SECRET_KEY'),
        'previous_signature_secret_key' => env('MIDTRANS_PREVIOUS_SIGNATURE_SECRET_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
        'live_payments_enabled' => (bool) env('MIDTRANS_LIVE_PAYMENTS_ENABLED', false),
    ],
];

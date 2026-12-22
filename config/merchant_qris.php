<?php

return [
    'decoder' => [
        'enabled' => (bool) env('MERCHANT_QRIS_DECODER_ENABLED', false),
        'worker_path' => env('MERCHANT_QRIS_DECODER_WORKER_PATH'),
        'sandbox_path' => '/usr/bin/bwrap',
        'max_input_bytes' => 12_001_000,
        'max_original_bytes' => 2 * 1024 * 1024,
        'conversion_timeout_seconds' => 2,
        'max_output_bytes' => 16_384,
        'timeout_seconds' => 3,
        'cpu_seconds' => 2,
        'memory_bytes' => 268_435_456,
        'max_concurrent_workers' => 1,
    ],
];

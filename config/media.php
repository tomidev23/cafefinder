<?php

return [
    'disk' => env('MEDIA_STORAGE_DISK', 'media'),
    'staging_disk' => 'media-staging',
    'staging_lock_path' => storage_path('framework/cache/media-staging-locks'),
    'cleanup_lock_path' => storage_path('framework/cache/media-cleanup-locks'),
    'cleanup' => [
        'retired_retention_days' => (int) env('MEDIA_RETIRED_RETENTION_DAYS', 30),
        'orphan_grace_days' => (int) env('MEDIA_ORPHAN_GRACE_DAYS', 7),
        'staging_retention_hours' => (int) env('MEDIA_STAGING_RETENTION_HOURS', 24),
        'batch_size' => (int) env('MEDIA_CLEANUP_BATCH_SIZE', 100),
        'claim_minutes' => (int) env('MEDIA_CLEANUP_CLAIM_MINUTES', 30),
        'execution_enabled' => (bool) env('MEDIA_CLEANUP_EXECUTION_ENABLED', false),
        'schedule_enabled' => false,
    ],
    'quota' => [
        'enabled' => (bool) env('MEDIA_QUOTA_ENABLED', false),
        'default_bytes' => env('MEDIA_DEFAULT_QUOTA_BYTES'),
        'per_cafe_bytes' => [],
    ],
    'capacity' => [
        'warning_percent' => (int) env('MEDIA_CAPACITY_WARNING_PERCENT', 80),
        'critical_percent' => (int) env('MEDIA_CAPACITY_CRITICAL_PERCENT', 90),
    ],
    'profile' => [
        'max_input_bytes' => 2 * 1024 * 1024,
        'max_width' => 4096,
        'max_height' => 4096,
        'max_pixels' => 4_000_000,
        'max_output_side' => 1280,
        'webp_quality' => 82,
        'variants' => ['thumbnail' => 480, 'standard' => 800],
    ],
    'promotion' => [
        'max_input_bytes' => 2 * 1024 * 1024,
        'max_width' => 4096,
        'max_height' => 4096,
        'max_pixels' => 4_000_000,
        'max_output_side' => 1600,
        'webp_quality' => 82,
        'variants' => ['thumbnail' => 640, 'standard' => 960],
    ],
    'menu_item' => [
        'max_input_bytes' => 2 * 1024 * 1024,
        'max_width' => 4096,
        'max_height' => 4096,
        'max_pixels' => 4_000_000,
        'max_output_side' => 800,
        'webp_quality' => 82,
        'variants' => ['thumbnail' => 320],
    ],
];

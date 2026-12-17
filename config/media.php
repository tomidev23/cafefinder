<?php

return [
    'disk' => env('MEDIA_STORAGE_DISK', 'media'),
    'staging_disk' => 'media-staging',
    'profile' => [
        'max_input_bytes' => 2 * 1024 * 1024,
        'max_width' => 4096,
        'max_height' => 4096,
        'max_pixels' => 4_000_000,
        'max_output_side' => 1280,
        'webp_quality' => 82,
    ],
    'promotion' => [
        'max_input_bytes' => 2 * 1024 * 1024,
        'max_width' => 4096,
        'max_height' => 4096,
        'max_pixels' => 4_000_000,
        'max_output_side' => 1600,
        'webp_quality' => 82,
    ],
];

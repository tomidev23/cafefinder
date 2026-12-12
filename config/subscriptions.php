<?php

return [
    'trial_rollout_enabled' => env('SUBSCRIPTIONS_TRIAL_ROLLOUT_ENABLED', false),
    'growth_trial_benefits_enabled' => env('SUBSCRIPTIONS_GROWTH_TRIAL_BENEFITS_ENABLED', false),
    'trial_days' => 14,
    'grace_period_days' => 7,
    'lifecycle_batch_size' => 100,
    'display_timezone' => 'Asia/Jakarta',
    'entitlements_enabled' => env('SUBSCRIPTIONS_ENTITLEMENTS_ENABLED', false),
    'features' => [
        'homepage_spotlight' => env('SUBSCRIPTIONS_HOMEPAGE_SPOTLIGHT_ENABLED', false),
        'search_priority' => env('SUBSCRIPTIONS_SEARCH_PRIORITY_ENABLED', false),
        'owner_insights' => env('SUBSCRIPTIONS_OWNER_INSIGHTS_ENABLED', false),
        'promotional_slots' => env('SUBSCRIPTIONS_PROMOTIONAL_PLACEMENTS_ENABLED', false),
    ],
];

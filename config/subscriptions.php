<?php

return [
    'trial_rollout_enabled' => env('SUBSCRIPTIONS_TRIAL_ROLLOUT_ENABLED', false),
    'growth_trial_benefits_enabled' => env('SUBSCRIPTIONS_GROWTH_TRIAL_BENEFITS_ENABLED', false),
    'trial_days' => 14,
    'grace_period_days' => 7,
    'lifecycle_batch_size' => 100,
    'display_timezone' => 'Asia/Jakarta',
];

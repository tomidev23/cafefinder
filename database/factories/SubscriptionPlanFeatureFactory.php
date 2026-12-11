<?php

namespace Database\Factories;

use App\Enums\SubscriptionFeatureCode;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanFeature;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SubscriptionPlanFeature>
 */
class SubscriptionPlanFeatureFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subscription_plan_id' => SubscriptionPlan::factory(),
            'feature_code' => SubscriptionFeatureCode::CAFE_PROFILE,
            'feature_value' => true,
            'is_implemented' => true,
            'sort_order' => 0,
        ];
    }
}

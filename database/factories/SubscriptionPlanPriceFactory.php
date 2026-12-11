<?php

namespace Database\Factories;

use App\Enums\BillingInterval;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SubscriptionPlanPrice>
 */
class SubscriptionPlanPriceFactory extends Factory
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
            'currency' => 'IDR',
            'billing_interval' => BillingInterval::MONTHLY,
            'version' => 1,
            'amount' => 149000,
            'effective_from' => now()->startOfDay(),
            'effective_until' => null,
            'is_available' => true,
        ];
    }
}

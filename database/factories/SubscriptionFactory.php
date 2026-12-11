<?php

namespace Database\Factories;

use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\Subscription;
use App\Models\SubscriptionPlanPrice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subscription>
 */
class SubscriptionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cafe_id' => Cafe::factory(),
            'subscription_plan_price_id' => SubscriptionPlanPrice::factory(),
            'status' => SubscriptionStatus::PENDING_PAYMENT,
            'current_period_starts_at' => null,
            'current_period_ends_at' => null,
            'trial_starts_at' => null,
            'trial_ends_at' => null,
            'grace_period_ends_at' => null,
            'cancel_at_period_end' => false,
            'cancellation_scheduled_at' => null,
            'canceled_at' => null,
            'ended_at' => null,
        ];
    }
}

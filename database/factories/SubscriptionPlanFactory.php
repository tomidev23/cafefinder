<?php

namespace Database\Factories;

use App\Enums\SubscriptionPlanStatus;
use App\Models\SubscriptionPlan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SubscriptionPlan>
 */
class SubscriptionPlanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'slug' => Str::slug(fake()->unique()->words(2, true)),
            'name' => fake()->words(2, true),
            'eyebrow' => fake()->sentence(3),
            'description' => fake()->sentence(),
            'status' => SubscriptionPlanStatus::ACTIVE,
            'sort_order' => fake()->numberBetween(0, 50),
        ];
    }
}

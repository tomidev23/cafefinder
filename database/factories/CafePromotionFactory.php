<?php

namespace Database\Factories;

use App\Enums\CafePromotionStatus;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CafePromotion>
 */
class CafePromotionFactory extends Factory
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
            'created_by' => User::factory()->state(['role' => 'owner']),
            'title' => fake()->sentence(4),
            'description' => fake()->optional()->paragraph(),
            'media_path' => null,
            'destination_menu_item_id' => null,
            'status' => CafePromotionStatus::DRAFT,
            'starts_at' => null,
            'ends_at' => null,
            'activated_at' => null,
            'paused_at' => null,
            'pause_reason_code' => null,
        ];
    }
}

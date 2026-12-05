<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\CafeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CafeSeederReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_cafe_seeder_does_not_mark_reviews_verified_without_an_order(): void
    {
        User::factory()->create(['role' => 'visitor']);

        $this->seed(CafeSeeder::class);

        $this->assertSame(
            0,
            DB::table('reviews')
                ->where('verified', true)
                ->whereNull('order_id')
                ->count(),
        );
    }
}

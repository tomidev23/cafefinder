<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LandingPageDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_landing_page_returns_card_fields_and_featured_placement_references(): void
    {
        $cafe = Cafe::factory()->create([
            'name' => 'Kopi Batam Center',
            'area' => 'Batam Center',
            'note' => 'Roastery spesialti untuk WFH.',
            'price_min' => 25000,
            'price_max' => 50000,
            'wifi_rating' => 5,
            'wifi_speed' => 120,
            'coworking' => true,
            'long_table' => true,
            'mushola' => false,
            'smoking' => false,
            'image' => '/images/cafe-placeholder.svg',
            'is_open' => true,
        ]);

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Welcome')
                ->where('homeData.stats.cafeCount', 1)
                ->where('homeData.featured.0.id', $cafe->id)
                ->where('homeData.featured.0.placement', 'organic')
                ->where('homeData.cafes.0.desc', 'Roastery spesialti untuk WFH.')
                ->where('homeData.cafes.0.price_range', 'Rp 25k–50k')
                ->where('homeData.cafes.0.image', '/images/cafe-placeholder.svg')
                ->where('homeData.cafes.0.tags', ['WFH Friendly', 'WiFi Cepat', 'Long Table'])
                ->where('homeData.favoriteCafeIds', []));
    }

    public function test_authenticated_user_can_toggle_favorite_and_see_it_on_landing_page(): void
    {
        $user = User::factory()->create(['role' => 'visitor']);
        $cafe = Cafe::factory()->create(['name' => 'Kopi Favorit']);

        $this->actingAs($user)
            ->post(route('visitor.favorites.toggle', $cafe))
            ->assertRedirect();

        $this->assertDatabaseHas('favorites', [
            'user_id' => $user->id,
            'cafe_id' => $cafe->id,
        ]);

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('homeData.favoriteCafeIds', [$cafe->id]));

        $this->actingAs($user)
            ->post(route('visitor.favorites.toggle', $cafe))
            ->assertRedirect();

        $this->assertDatabaseMissing('favorites', [
            'user_id' => $user->id,
            'cafe_id' => $cafe->id,
        ]);
    }
}

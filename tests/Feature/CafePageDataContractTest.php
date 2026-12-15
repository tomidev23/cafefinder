<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use App\Services\Cafe\PublicCafePageData;
use App\Services\CafePageData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CafePageDataContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_projection_preserves_public_visibility_order_and_legacy_aliases(): void
    {
        $lowerRatedCafe = Cafe::factory()->create([
            'name' => 'Kopi Pagi',
            'slug' => 'kopi-pagi-contract',
            'rating' => 4.2,
            'reviews_count' => 12,
        ]);
        $higherRatedCafe = Cafe::factory()->create([
            'name' => 'Kopi Sore',
            'slug' => 'kopi-sore-contract',
            'rating' => 4.9,
            'reviews_count' => 31,
        ]);
        Cafe::factory()->create([
            'name' => 'Cafe Archived',
            'slug' => 'cafe-archived-contract',
            'archived_at' => now(),
        ]);
        Cafe::factory()->create([
            'name' => 'Cafe Suspended',
            'slug' => 'cafe-suspended-contract',
            'suspended_at' => now(),
        ]);

        $data = app(CafePageData::class)->home();

        $this->assertSame([$higherRatedCafe->id, $lowerRatedCafe->id], array_column($data['cafes'], 'id'));
        $this->assertArrayNotHasKey('ranking', $data);
        $this->assertSame('Kopi Sore', $data['cafes'][0]['name']);
        $this->assertSame(4.9, (float) $data['cafes'][0]['rating']);
        $this->assertSame($data['cafes'][0]['image'], $data['cafes'][0]['image_url']);
        $this->assertSame($data['cafes'][0]['price'], $data['cafes'][0]['price_range']);
        $this->assertSame([
            'id' => $higherRatedCafe->id,
            'placement' => 'organic',
            'isSponsored' => false,
        ], $data['featured'][0]);
        $this->assertSame(2, $data['stats']['cafeCount']);
    }

    public function test_visitor_initial_projection_is_bounded_and_omits_duplicate_and_interactive_payloads(): void
    {
        $cafes = Cafe::factory()->count(15)->create();
        $data = app(CafePageData::class)->visitor(null);

        $this->assertCount(12, $data['visitorCafes']);
        $this->assertArrayNotHasKey('cafes', $data);
        $this->assertArrayNotHasKey('ranking', $data);
        $this->assertArrayNotHasKey('podium', $data);
        $this->assertArrayNotHasKey('areas', $data);
        $this->assertArrayNotHasKey('orders', $data);
        $this->assertArrayNotHasKey('visitorReservations', $data);
        $this->assertArrayNotHasKey('defaultLiveOrder', $data);
        $this->assertArrayNotHasKey('menuItems', $data['visitorCafes'][0]);
        $this->assertArrayNotHasKey('tables', $data['visitorCafes'][0]);
        $this->assertSame([], $data['visitorStamps']);
        $this->assertSame([], $data['visitorFavoriteCafeIds']);
        $this->assertNull($data['latestVerifiedReview']);
        $this->assertSame(0, $data['visitorStats']['stampsCount']);
        $this->assertSame(0, $data['visitorStats']['ordersCount']);
        $this->assertSame($cafes->count(), $data['visitorStats']['totalCafesCount']);
    }

    public function test_visitor_selected_cafe_deep_link_uses_a_single_public_card_projection(): void
    {
        $cafe = Cafe::factory()->create(['slug' => 'selected-cafe-contract']);
        Cafe::factory()->create(['slug' => 'hidden-cafe-contract', 'archived_at' => now()]);
        $pageData = app(PublicCafePageData::class);

        $this->assertSame($cafe->id, $pageData->visitorCafeByIdentifier($cafe->slug)['id']);
        $this->assertNull($pageData->visitorCafeByIdentifier('hidden-cafe-contract'));
    }

    public function test_authenticated_visitor_dashboard_keeps_initial_props_bounded_and_history_on_existing_endpoints(): void
    {
        Cafe::factory()->count(15)->create();
        $visitor = User::factory()->create(['role' => 'visitor']);

        $this->actingAs($visitor)
            ->get(route('dashboard.role', ['role' => 'visitor']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('visitorCafes', 12)
                ->missing('cafes')
                ->missing('ranking')
                ->missing('podium')
                ->missing('areas')
                ->missing('orders')
                ->missing('visitorReservations')
                ->missing('defaultLiveOrder')
                ->missing('visitorCafeCatalog')
                ->where('selectedCafe', null)
                ->missing('promotedDeals')
                ->where('visitorStats.totalCafesCount', 15));
    }

    public function test_authenticated_visitor_can_open_a_selected_public_cafe_outside_initial_recommendations(): void
    {
        $cafes = Cafe::factory()->count(13)->create();
        $selectedCafe = $cafes->last();
        $visitor = User::factory()->create(['role' => 'visitor']);

        $this->actingAs($visitor)
            ->get(route('dashboard.role', ['role' => 'visitor', 'cafe' => $selectedCafe->slug]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('selectedCafe.id', $selectedCafe->id)
                ->where('selectedCafe.slug', $selectedCafe->slug)
                ->missing('selectedCafe.menuItems')
                ->missing('selectedCafe.owner_id'));
    }

    public function test_visitor_favorites_are_scoped_to_initial_recommendations_and_search_finds_other_public_cafes(): void
    {
        $cafes = Cafe::factory()->count(13)->create();
        $outsideCafe = $cafes->last();
        $outsideCafe->forceFill(['rating' => 2.0])->save();
        $visitor = User::factory()->create(['role' => 'visitor']);
        DB::table('favorites')->insert([
            'user_id' => $visitor->id, 'cafe_id' => $cafes->first()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('favorites')->insert([
            'user_id' => $visitor->id, 'cafe_id' => $outsideCafe->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $visitorData = app(CafePageData::class)->visitor($visitor);
        $this->assertCount(12, $visitorData['visitorCafes']);
        $this->assertSame([$cafes->first()->id], $visitorData['visitorFavoriteCafeIds']);

        $this->getJson(route('api.cafes.index', ['q' => $outsideCafe->name]))
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.id', $outsideCafe->id);
    }

    public function test_favorite_status_is_private_role_checked_and_bounded_to_fifty_cafes(): void
    {
        $visitor = User::factory()->create(['role' => 'visitor']);
        $cafes = Cafe::factory()->count(13)->create();
        DB::table('favorites')->insert([
            'user_id' => $visitor->id, 'cafe_id' => $cafes[1]->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($visitor)->getJson(route('visitor.favorites.status', [
            'cafe_ids' => [$cafes[0]->id, $cafes[1]->id],
        ]))->assertOk()->assertExactJson(['favoriteCafeIds' => [$cafes[1]->id]]);

        $anotherVisitor = User::factory()->create(['role' => 'visitor']);
        $this->actingAs($anotherVisitor)->getJson(route('visitor.favorites.status', [
            'cafe_ids' => [$cafes[0]->id, $cafes[1]->id],
        ]))->assertOk()->assertExactJson(['favoriteCafeIds' => []]);

        $this->actingAs(User::factory()->unverified()->create(['role' => 'visitor']))
            ->getJson(route('visitor.favorites.status', ['cafe_ids' => [$cafes[0]->id]]))
            ->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'owner']))
            ->getJson(route('visitor.favorites.status', ['cafe_ids' => [$cafes[0]->id]]))
            ->assertForbidden();
        $this->actingAs($visitor)->getJson(route('visitor.favorites.status', [
            'cafe_ids' => $cafes->pluck('id')->all(),
        ]))->assertOk()->assertExactJson(['favoriteCafeIds' => [$cafes[1]->id]]);
        $additionalCafes = Cafe::factory()->count(38)->create();
        $this->actingAs($visitor)->getJson(route('visitor.favorites.status', [
            'cafe_ids' => [...$cafes->pluck('id')->all(), ...$additionalCafes->pluck('id')->all()],
        ]))->assertUnprocessable()->assertJsonValidationErrors('cafe_ids');
        $this->actingAs($visitor)->getJson(route('visitor.favorites.status', [
            'cafe_ids' => [PHP_INT_MAX],
        ]))->assertUnprocessable()->assertJsonValidationErrors('cafe_ids');
    }
}

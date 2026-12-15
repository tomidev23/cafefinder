<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CafeSearchV2Test extends TestCase
{
    use RefreshDatabase;

    public function test_v2_search_returns_bounded_pages_with_stable_order_and_keeps_legacy_contract(): void
    {
        $cafes = Cafe::factory()->count(45)->create([
            'name' => 'Coffee House',
            'rating' => 4.5,
            'reviews_count' => 10,
        ]);
        $expectedIds = $cafes->pluck('id')->sort()->values()->all();

        $firstPage = $this->getJson('/api/v2/cafes')->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('count', 20)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.per_page', 20)
            ->assertJsonPath('pagination.has_more', true);
        $secondPage = $this->getJson('/api/v2/cafes?page=2')->assertOk()
            ->assertJsonPath('count', 20)
            ->assertJsonPath('pagination.has_more', true);
        $thirdPage = $this->getJson('/api/v2/cafes?page=3')->assertOk()
            ->assertJsonPath('count', 5)
            ->assertJsonPath('pagination.has_more', false);
        $traversedIds = collect([$firstPage, $secondPage, $thirdPage])
            ->flatMap(fn ($response) => array_column($response->json('data'), 'id'))
            ->all();

        $this->assertSame($expectedIds, $traversedIds);
        $this->assertCount(count(array_unique($traversedIds)), $traversedIds);
        $this->assertArrayNotHasKey('owner_id', $firstPage->json('data.0'));
        $this->assertArrayNotHasKey('store_code', $firstPage->json('data.0'));

        $this->getJson('/api/cafes')->assertOk()
            ->assertJsonPath('count', 45)
            ->assertJsonMissingPath('pagination');
    }

    public function test_v2_search_enforces_page_limits_and_rejects_invalid_parameters(): void
    {
        foreach ([
            '/api/v2/cafes?page=0' => 'page',
            '/api/v2/cafes?per_page=51' => 'per_page',
            '/api/v2/cafes?page=10002' => 'page',
            '/api/v2/cafes?page=202&per_page=50' => 'page',
            '/api/v2/cafes?sort=distance' => 'sort',
            '/api/v2/cafes?sort=relevance' => 'sort',
            '/api/v2/cafes?from_lat=91&from_lng=104' => 'from_lat',
            '/api/v2/cafes?radius=1000' => 'from_lat',
        ] as $url => $field) {
            $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->getJson('/api/v2/cafes?q=missing-cafe')
            ->assertOk()
            ->assertExactJson([
                'status' => 'success',
                'count' => 0,
                'data' => [],
                'pagination' => [
                    'current_page' => 1,
                    'per_page' => 20,
                    'has_more' => false,
                ],
            ]);
    }

    public function test_v2_relevance_ties_use_id_as_a_stable_pagination_tie_breaker(): void
    {
        $cafes = Cafe::factory()->count(47)->create([
            'name' => 'Coffee House',
            'area' => 'Nagoya',
            'rating' => 4.5,
        ]);
        $expectedIds = $cafes->pluck('id')->sort()->values()->all();

        $pages = collect([1, 2, 3])->map(fn (int $page) => $this->getJson('/api/v2/cafes?q=Coffee&per_page=20&page='.$page)
            ->assertOk());
        $traversedIds = $pages->flatMap(fn ($response) => array_column($response->json('data'), 'id'))->all();

        $this->assertSame($expectedIds, $traversedIds);
        $this->assertCount(count(array_unique($traversedIds)), $traversedIds);
        $this->assertFalse($pages[2]->json('pagination.has_more'));
    }

    public function test_v2_preserves_explicit_rating_order_and_hero_note_search(): void
    {
        $ratingLow = Cafe::factory()->create(['rating' => 3.0, 'reviews_count' => 4]);
        $ratingHigh = Cafe::factory()->create(['rating' => 4.9, 'reviews_count' => 10]);
        $noteOnly = Cafe::factory()->create([
            'name' => 'Coffee Shop',
            'note' => 'Area nyaman untuk membaca',
            'rating' => 3.5,
        ]);

        $this->getJson('/api/v2/cafes?sort=rating')
            ->assertOk()
            ->assertJsonPath('data.0.id', $ratingHigh->id)
            ->assertJsonPath('data.1.id', $noteOnly->id)
            ->assertJsonPath('data.2.id', $ratingLow->id);
        $this->getJson('/api/v2/cafes?q=membaca')
            ->assertOk()
            ->assertJsonPath('count', 0);
        $this->getJson('/api/v2/cafes?q=membaca&search_context=hero&per_page=6')
            ->assertOk()
            ->assertJsonPath('data.0.id', $noteOnly->id);

        $numericName = Cafe::factory()->create(['name' => 'Coffee 0']);
        $this->getJson('/api/v2/cafes?q=0&sort=relevance')
            ->assertOk()
            ->assertJsonPath('data.0.id', $numericName->id);
    }

    public function test_v2_applies_filters_before_pagination_and_preserves_archived_menu_category_semantics(): void
    {
        $eligible = Cafe::factory()->create(['name' => 'Eligible Coffee', 'coworking' => true]);
        Cafe::factory()->count(24)->create(['name' => 'Other Coffee', 'coworking' => false]);
        $categoryId = DB::table('menu_categories')->insertGetId([
            'cafe_id' => $eligible->id,
            'name' => 'Seasonal',
            'slug' => 'seasonal-v2',
        ]);
        DB::table('menu_items')->insert([
            'cafe_id' => $eligible->id,
            'category_id' => $categoryId,
            'name' => 'Sold out seasonal drink',
            'price' => 23000,
            'in_stock' => false,
        ]);
        $other = Cafe::factory()->create(['name' => 'Archived Category Coffee']);
        $archivedCategoryId = DB::table('menu_categories')->insertGetId([
            'cafe_id' => $other->id,
            'name' => 'Seasonal',
            'slug' => 'seasonal-v2-archived',
        ]);
        DB::table('menu_items')->insert([
            'cafe_id' => $other->id,
            'category_id' => $archivedCategoryId,
            'name' => 'Archived drink',
            'price' => 23000,
            'in_stock' => true,
            'archived_at' => now(),
        ]);

        $this->getJson('/api/v2/cafes?q=Coffee&coworking=1&category=Seasonal&per_page=1')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.id', $eligible->id)
            ->assertJsonPath('pagination.has_more', false);
    }

    public function test_viewport_markers_are_bounded_include_selected_cafe_and_support_antimeridian_bounds(): void
    {
        $cafes = Cafe::factory()->count(205)->create([
            'latitude' => 1.1,
            'longitude' => 179.5,
        ]);
        $selected = $cafes->last();

        $this->getJson('/api/v2/cafes/viewport?north=2&south=0&east=-170&west=170&selected_id='.$selected->id)
            ->assertOk()
            ->assertJsonPath('count', 200)
            ->assertJsonPath('limited', true)
            ->assertJsonPath('limit', 200)
            ->assertJsonPath('data.0.id', $selected->id)
            ->assertJsonMissingPath('data.0.owner_id')
            ->assertJsonMissingPath('data.0.menuItems');

        $this->getJson('/api/v2/cafes/viewport?north=0&south=1&east=180&west=-180')
            ->assertUnprocessable();
    }

    public function test_exact_radius_filter_keeps_zero_radius_and_rounding_boundary_behavior(): void
    {
        $samePoint = Cafe::factory()->create(['latitude' => 1.0, 'longitude' => 104.0]);
        Cafe::factory()->create(['latitude' => 1.0, 'longitude' => 104.001]);

        $this->getJson('/api/v2/cafes?from_lat=1&from_lng=104&radius=0')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.id', $samePoint->id)
            ->assertJsonPath('data.0.distance', 0);
    }

    public function test_radius_search_handles_antimeridian_near_pole_and_existing_rounding_boundary(): void
    {
        $acrossAntimeridian = Cafe::factory()->create([
            'latitude' => 0,
            'longitude' => -179.99,
        ]);
        Cafe::factory()->create([
            'latitude' => 0,
            'longitude' => 0,
        ]);

        $antimeridianResponse = $this->getJson('/api/v2/cafes?from_lat=0&from_lng=179.99&radius=2500')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.id', $acrossAntimeridian->id);
        $this->assertSame(2224, $antimeridianResponse->json('data.0.distance'));

        $this->getJson('/api/v2/cafes?from_lat=0&from_lng=179.99&radius=2223')
            ->assertOk()
            ->assertJsonPath('count', 0);

        $nearPole = Cafe::factory()->create([
            'latitude' => 89.99,
            'longitude' => 90,
        ]);

        $nearPoleResponse = $this->getJson('/api/v2/cafes?from_lat=89.99&from_lng=0&radius=1800')
            ->assertOk()
            ->assertJsonPath('data.0.id', $nearPole->id);
        $nearPoleDistance = $nearPoleResponse->json('data.0.distance');
        $this->assertGreaterThan(1500, $nearPoleDistance);
        $this->assertLessThan(1600, $nearPoleDistance);

        $roundedBoundary = Cafe::factory()->create([
            'latitude' => 0,
            'longitude' => 0.00001,
        ]);

        $this->getJson('/api/v2/cafes?from_lat=0&from_lng=0&radius=1')
            ->assertOk()
            ->assertJsonFragment(['id' => $roundedBoundary->id]);
        $this->getJson('/api/v2/cafes?from_lat=0&from_lng=0&radius=0')
            ->assertOk()
            ->assertJsonMissing(['id' => $roundedBoundary->id]);
    }

    public function test_v2_returns_safe_operational_eligibility_without_owner_details(): void
    {
        $activeOwner = User::factory()->create(['role' => 'owner']);
        $inactiveOwner = User::factory()->create(['role' => 'owner', 'deactivated_at' => now()]);
        $eligibleCafe = Cafe::factory()->create(['owner_id' => $activeOwner->id, 'is_open' => true]);
        $inactiveCafe = Cafe::factory()->create(['owner_id' => $inactiveOwner->id, 'is_open' => true]);

        $response = $this->getJson('/api/v2/cafes?sort=name')->assertOk();

        $eligible = collect($response->json('data'))->firstWhere('id', $eligibleCafe->id);
        $inactive = collect($response->json('data'))->firstWhere('id', $inactiveCafe->id);

        $this->assertTrue($eligible['canOrderNow']);
        $this->assertTrue($eligible['canReserve']);
        $this->assertFalse($inactive['canOrderNow']);
        $this->assertFalse($inactive['canReserve']);
        $this->assertArrayNotHasKey('owner_id', $eligible);
        $this->assertArrayNotHasKey('_public_owner_deactivated_at', $eligible);
        $this->assertArrayNotHasKey('_search_priority', $eligible);
        $this->assertArrayNotHasKey('searchPriorityEligible', $eligible);
    }

    public function test_chunked_top_k_search_preserves_global_relevance_order_across_pages(): void
    {
        $prefixMatches = Cafe::factory()->count(1_005)->create([
            'name' => 'Brew Harbor',
            'area' => 'Nagoya',
        ]);
        $exactMatch = Cafe::factory()->create(['name' => 'Brew', 'area' => 'Batam']);
        $containsMatch = Cafe::factory()->create(['name' => 'Harbor Brew', 'area' => 'Batam']);
        $expectedIds = [
            (int) $exactMatch->id,
            ...$prefixMatches->sortBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            (int) $containsMatch->id,
        ];

        $pageCount = (int) ceil(count($expectedIds) / 50);
        $traversedIds = [];
        for ($page = 1; $page <= $pageCount; $page++) {
            $response = $this->getJson('/api/v2/cafes?q=Brew&sort=relevance&per_page=50&page='.$page)
                ->assertOk();
            $traversedIds = [...$traversedIds, ...array_column($response->json('data'), 'id')];
            $this->assertSame($page < $pageCount, $response->json('pagination.has_more'));
        }

        $this->assertSame($expectedIds, $traversedIds);
        $this->assertCount(count(array_unique($traversedIds)), $traversedIds);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DataMinimizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_cafe_responses_exclude_internal_identifiers(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['store_code' => 'CF-PRIVATE']);

        $this->getJson(route('api.cafes.index', ['from_lat' => 1.1, 'from_lng' => 104.0]))
            ->assertOk()
            ->assertJsonPath('data.0.id', $cafe->id)
            ->assertJsonStructure(['data' => [['lat', 'lng', 'distance', 'distance_formatted']]])
            ->assertJsonMissingPath('data.0.store_code')
            ->assertJsonMissingPath('data.0.owner_id');

        $this->getJson(route('api.cafes.show', $cafe->id))
            ->assertOk()
            ->assertJsonPath('data.name', $cafe->name)
            ->assertJsonMissingPath('data.store_code')
            ->assertJsonMissingPath('data.owner_id');

        $this->get('/')->assertOk()->assertInertia(fn ($page) => $page
            ->where('homeData.cafes.0.id', $cafe->id)
            ->missing('homeData.cafes.0.store_code'));

        $visitor = User::factory()->create();
        $this->actingAs($visitor)->get(route('dashboard.role', ['role' => 'visitor']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('visitorCafes.0.id', $cafe->id)
                ->missing('visitorCafes.0.store_code'));

        $this->actingAs($owner)->get(route('dashboard.role', ['role' => 'owner']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('cafeProfile.store_code', $cafe->store_code)
                ->missing('cafeProfile.owner_id'));
    }

    public function test_shared_auth_user_contains_only_attributes_used_by_the_ui(): void
    {
        $user = User::factory()->create([
            'staff_code' => 'CSR-DO-NOT-SHARE',
            'store_code' => 'CF-PRIVATE',
            'phone' => '08111111111',
            'pos_permissions' => ['transactions'],
            'cashier_pin' => 'test-hidden-value',
        ]);

        $this->actingAs($user)->get(route('profile.edit'))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('auth.user', 4)
                ->where('auth.user.name', $user->name)
                ->where('auth.user.email', $user->email)
                ->where('auth.user.role', 'visitor')
                ->has('auth.user.email_verified_at'));
    }

    public function test_owner_schedule_does_not_expose_reassigned_cashier_details(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['store_code' => 'CF-OLD']);
        $otherCafe = Cafe::factory()->create(['store_code' => 'CF-NEW']);
        $reassignedCashier = User::factory()->for($otherCafe, 'cafe')->create(['role' => 'cashier']);
        $shiftId = DB::table('work_shifts')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Morning Shift',
            'starts_at' => now(),
        ]);
        DB::table('shift_assignments')->insert([
            'shift_id' => $shiftId,
            'user_id' => $reassignedCashier->id,
            'position' => 'Cashier',
        ]);

        $this->actingAs($owner)->get(route('dashboard.role', ['role' => 'owner']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('scheduleShifts.0.id', $shiftId)
                ->has('scheduleShifts.0.staff', 0));
    }

    public function test_on_demand_order_catalog_does_not_use_category_details_from_another_cafe(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['rating' => 5]);
        $otherCafe = Cafe::factory()->create(['rating' => 4]);
        $categoryId = DB::table('menu_categories')->insertGetId([
            'cafe_id' => $otherCafe->id,
            'name' => 'Other Cafe Category',
            'slug' => 'other-cafe-category',
        ]);
        DB::table('menu_items')->insert([
            'cafe_id' => $cafe->id,
            'category_id' => $categoryId,
            'name' => 'Cold Brew',
            'price' => 25000,
            'in_stock' => true,
        ]);

        $visitor = User::factory()->create();

        $this->actingAs($visitor)->get(route('dashboard.role', ['role' => 'visitor']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('visitorCafes.0.id', $cafe->id)
                ->missing('visitorCafes.0.menuItems'));

        $this->getJson(route('visitor.cafes.order-catalog', $cafe->id))
            ->assertOk()
            ->assertJsonPath('menuItems.0.name', 'Cold Brew')
            ->assertJsonPath('menuItems.0.category', 'Signature');
    }
}

<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use App\Services\CafePageData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DashboardRoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_user_can_only_access_owner_dashboard(): void
    {
        $cafe = Cafe::factory()->create([
            'store_code' => 'CF-OWN001',
        ]);

        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $cafe->store_code,
        ]);
        $cafe->owner()->associate($owner)->save();

        $this->actingAs($owner)
            ->get(route('dashboard.role', ['role' => 'owner']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->where('role', 'owner'));

        $this->actingAs($owner)
            ->from(route('dashboard.role', ['role' => 'owner']))
            ->get(route('dashboard.role', ['role' => 'admin']))
            ->assertForbidden();
    }

    #[DataProvider('invalidStoreCodes')]
    public function test_owner_without_a_matching_cafe_cannot_access_operational_dashboard(?string $storeCode): void
    {
        Cafe::factory()->create([
            'store_code' => 'ART-88',
            'name' => 'Default Tenant Cafe',
        ]);

        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $storeCode,
        ]);

        $this->actingAs($owner)
            ->get(route('dashboard.role', ['role' => 'owner']))
            ->assertNotFound();
    }

    #[DataProvider('invalidStoreCodes')]
    public function test_owner_page_data_does_not_include_a_default_or_missing_cafe(?string $storeCode): void
    {
        $cafe = Cafe::factory()->create([
            'store_code' => 'ART-88',
            'name' => 'Default Tenant Cafe',
        ]);

        User::factory()->create([
            'role' => 'cashier',
            'store_code' => $cafe->store_code,
        ]);

        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $storeCode,
        ]);

        $pageData = app(CafePageData::class)->owner($owner);

        $this->assertNull($pageData['cafeProfile']);
        $this->assertSame([], $pageData['liveOrders']);
        $this->assertSame(0, $pageData['cashierKpis']['totalCashiers']);
    }

    #[DataProvider('invalidStoreCodes')]
    public function test_pos_page_data_does_not_include_a_default_or_missing_cafe(?string $storeCode): void
    {
        $cafe = Cafe::factory()->create([
            'store_code' => 'ART-88',
            'name' => 'Default Tenant Cafe',
        ]);
        $categoryId = DB::table('menu_categories')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Tenant Category',
            'slug' => 'tenant-category',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('menu_items')->insert([
            'cafe_id' => $cafe->id,
            'category_id' => $categoryId,
            'name' => 'Tenant Menu Item',
            'price' => 25000,
            'in_stock' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'store_code' => $storeCode,
        ]);

        $pageData = app(CafePageData::class)->pos($cashier);

        $this->assertSame([], $pageData['posProducts']);
        $this->assertSame([
            ['id' => 'all', 'label' => 'Semua Menu'],
        ], $pageData['posCategories']);
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function invalidStoreCodes(): array
    {
        return [
            'unassigned' => [null],
            'unknown' => ['CF-MISSING'],
        ];
    }

    public function test_visitor_receives_selected_cafe_from_landing_page_query(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::query()->create([
            'store_code' => 'CF-TEST01',
            'name' => 'Kopi Pilihan Kita',
            'slug' => 'kopi-pilihan-kita',
            'area' => 'Batam Center',
            'address' => 'Jl. Engku Putri No. 1',
            'latitude' => 1.132,
            'longitude' => 104.04,
            'is_open' => true,
            'image' => '/images/cafe-placeholder.svg',
        ]);
        $cafe->forceFill(['owner_id' => $owner->id, 'verification_status' => 'approved'])->save();

        $visitor = User::factory()->create([
            'role' => 'visitor',
        ]);

        $this->actingAs($visitor)
            ->get(route('dashboard.role', [
                'role' => 'visitor',
                'tab' => 'orders',
                'cafe' => $cafe->slug,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->where('role', 'visitor')
                ->where('tab', 'orders')
                ->where('storeCode', null)
                ->where('selectedCafeSlug', $cafe->slug)
                ->where('visitorCafes.0.slug', $cafe->slug)
                ->where('visitorCafes.0.canOrderNow', true)
                ->where('visitorCafes.0.canReserve', true));
    }

    public function test_guest_selecting_cafe_is_redirected_back_to_selected_cafe_after_login(): void
    {
        $visitor = User::factory()->create([
            'role' => 'visitor',
        ]);

        $targetUrl = route('dashboard.role', [
            'role' => 'visitor',
            'cafe' => 'kopi-senja',
            'tab' => 'orders',
        ], absolute: false);

        $this->get($targetUrl)
            ->assertRedirect(route('login'));

        $this->post('/login', [
            'email' => $visitor->email,
            'password' => 'password',
        ])->assertRedirect($targetUrl);
    }

    public function test_landing_page_and_visitor_dashboard_return_empty_cafes_when_database_is_empty(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Welcome')
                ->has('homeData.cafes', 0));

        $visitor = User::factory()->create(['role' => 'visitor']);

        $this->actingAs($visitor)
            ->get(route('dashboard.role', ['role' => 'visitor']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->has('visitorCafes', 0));
    }

    public function test_owner_can_manage_cafe_profile_menu_and_tables_for_visitors(): void
    {
        $cafe = Cafe::query()->create([
            'store_code' => 'CF-OWN001',
            'name' => 'Kopi Awal',
            'slug' => 'kopi-awal',
            'area' => 'Nagoya',
            'address' => 'Jl. Nagoya No. 1',
            'latitude' => 1.14,
            'longitude' => 104.01,
            'is_open' => true,
            'image' => '/images/cafe-placeholder.svg',
        ]);

        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $cafe->store_code,
        ]);
        $cafe->owner()->associate($owner);
        $cafe->forceFill(['verification_status' => 'approved'])->save();

        $this->actingAs($owner)
            ->patch(route('owner.cafe.update'), [
                'name' => 'Kopi Owner Baru',
                'area' => 'Batam Center',
                'address' => 'Jl. Engku Putri No. 99',
                'note' => 'Roastery spesialti baru.',
                'wifi_speed' => 100,
                'price_min' => 25000,
                'price_max' => 55000,
                'is_open' => true,
                'coworking' => true,
            ])
            ->assertRedirect();

        $this->actingAs($owner)
            ->post(route('owner.menu.store'), [
                'name' => 'V60 Gayo',
                'category' => 'Manual Brew',
                'price' => 38000,
                'serving_temperature' => 'hot',
                'barista_recommendation' => true,
                'in_stock' => true,
            ])
            ->assertRedirect();

        $this->actingAs($owner)
            ->post(route('owner.tables.store'), [
                'table_number' => '7',
                'capacity' => 4,
                'zone_name' => 'Indoor',
                'status' => 'available',
            ])
            ->assertRedirect();

        $visitor = User::factory()->create(['role' => 'visitor']);

        $this->actingAs($visitor)
            ->get(route('dashboard.role', [
                'role' => 'visitor',
                'cafe' => $cafe->slug,
                'tab' => 'orders',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('visitorCafes.0.name', 'Kopi Owner Baru')
                ->where('selectedCafe.name', 'Kopi Owner Baru')
                ->missing('visitorCafes.0.menuItems')
                ->missing('selectedCafe.tables'));

        $this->getJson(route('visitor.cafes.order-catalog', $cafe->id))
            ->assertOk()
            ->assertJsonPath('menuItems.0.name', 'V60 Gayo')
            ->assertJsonPath('tables.0.id', '7');
    }

    public function test_owner_receives_shift_options_privileges_and_can_update_cashier_shift(): void
    {
        $cafe = Cafe::query()->create([
            'store_code' => 'CF-SHF01',
            'name' => 'Kopi Shift Test',
            'slug' => 'kopi-shift-test',
            'area' => 'Batam Center',
            'address' => 'Jl. Raja Isa No. 5',
            'latitude' => 1.132,
            'longitude' => 104.04,
            'is_open' => true,
            'image' => '/images/cafe-placeholder.svg',
        ]);

        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $cafe->store_code,
        ]);
        $cafe->owner()->associate($owner)->save();

        $cashier = User::factory()->create([
            'role' => 'cashier',
            'store_code' => $cafe->store_code,
            'staff_code' => 'CSR-010',
            'cafe_id' => $cafe->id,
            'shift' => 'Pagi (07.00 – 15.00)',
        ]);

        $this->actingAs($owner)
            ->get(route('dashboard.role', ['role' => 'owner']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('cafeProfile.name', 'Kopi Shift Test')
                ->has('cashierShiftOptions', 1)
                ->has('cashierPrivileges', 7)
                ->where('cashierPrivileges.5.id', 'reservations')
                ->where('cashierKpis.totalCashiers', 1)
                ->where('cashierKpis.activeSessions', 0)
                ->where('cashierKpis.cashiersWithPin', 0)
                ->where('cashiers.0.hasPin', false)
                ->where('cashiers.0.privileges', []));

        $this->actingAs($owner)
            ->patch(route('owner.cashiers.shift', $cashier->staff_code), [
                'shift' => 'Sore (15.00 – 23.00)',
            ])
            ->assertRedirect();

        $this->assertSame('Sore (15.00 – 23.00)', $cashier->fresh()->shift);

        $this->actingAs($owner)
            ->patch(route('owner.cashiers.shift', $cashier->staff_code), [
                'shift' => '',
            ])
            ->assertRedirect();

        $this->assertNull($cashier->fresh()->shift);
    }

    public function test_owner_dashboard_aggregates_metrics_from_cafe_records(): void
    {
        $cafe = Cafe::query()->create([
            'store_code' => 'CF-BI0001',
            'name' => 'Kopi BI',
            'slug' => 'kopi-bi',
            'area' => 'Batam Center',
            'address' => 'Jl. Raja Isa No. 1',
            'latitude' => 1.132,
            'longitude' => 104.04,
            'is_open' => true,
            'image' => '/images/cafe-placeholder.svg',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $cafe->store_code,
        ]);
        $cafe->owner()->associate($owner)->save();
        $repeatCustomer = User::factory()->create(['role' => 'visitor']);
        $anotherCustomer = User::factory()->create(['role' => 'visitor']);
        $categoryId = DB::table('menu_categories')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Manual Brew',
            'slug' => 'manual-brew',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $menuItemId = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id,
            'category_id' => $categoryId,
            'name' => 'V60 Gayo',
            'price' => 2000,
            'in_stock' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $zoneId = DB::table('table_zones')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Indoor',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('cafe_tables')->insert([
            'zone_id' => $zoneId,
            'table_number' => '1',
            'capacity' => 4,
            'status' => 'occupied',
            'qr_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([
            [$repeatCustomer->id, 'BI-ORDER-001', 1000],
            [$repeatCustomer->id, 'BI-ORDER-002', 2000],
            [$anotherCustomer->id, 'BI-ORDER-003', 3000],
        ] as [$customerId, $orderCode, $amount]) {
            $orderId = DB::table('orders')->insertGetId([
                'cafe_id' => $cafe->id,
                'user_id' => $customerId,
                'order_code' => $orderCode,
                'order_type' => 'dine-in',
                'status' => 'completed',
                'subtotal' => $amount,
                'discount_amount' => 0,
                'tax_amount' => 0,
                'total_amount' => $amount,
                'ordered_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('order_items')->insert([
                'order_id' => $orderId,
                'menu_item_id' => $menuItemId,
                'quantity' => 1,
                'unit_price' => $amount,
                'total_price' => $amount,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('payments')->insert([
                'order_id' => $orderId,
                'method' => 'qris',
                'status' => 'paid',
                'amount' => $amount,
                'paid_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ([
            [$repeatCustomer->id, 4],
            [$anotherCustomer->id, 5],
        ] as [$reviewerId, $rating]) {
            DB::table('reviews')->insert([
                'cafe_id' => $cafe->id,
                'user_id' => $reviewerId,
                'rating' => $rating,
                'category' => 'Rasa',
                'content' => 'Kopi yang sangat enak.',
                'verified' => true,
                'helpful_count' => 0,
                'published_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->actingAs($owner)
            ->get(route('dashboard.role', ['role' => 'owner']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('branches.kopi-bi.revenue', 6000)
                ->where('branches.kopi-bi.orders', 3)
                ->where('branches.kopi-bi.averageTicket', 2000)
                ->where('branches.kopi-bi.repeatRate', 50)
                ->where('branches.kopi-bi.tablesOccupied', 1)
                ->where('branches.kopi-bi.tablesTotal', 1)
                ->where('branches.kopi-bi.averageRating', 4.5)
                ->where('branches.kopi-bi.positiveReviews', 2)
                ->where('branches.kopi-bi.settlements.0.amount', 6000)
                ->has('topMenuItems', 1)
                ->where('topMenuItems.0.units', 3)
                ->where('topMenuItems.0.revenue', 6000));
    }
}

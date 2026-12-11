<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_user_list_supports_server_pagination_search_and_filters(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        User::factory()->count(22)->create(['role' => 'visitor']);
        $target = User::factory()->create([
            'name' => 'Inactive Staff Searchable',
            'email' => 'inactive-staff@example.test',
            'role' => 'cashier',
            'email_verified_at' => null,
            'deactivated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->get(route('admin.users.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Users/Index')
                ->where('users.total', 24)
                ->where('users.per_page', 20)
                ->has('users.data', 20));

        $this->get(route('admin.users.index', ['role' => 'visitor', 'page' => 2]))
            ->assertOk()->assertInertia(fn ($page) => $page->where('users.total', 22)
            ->where('users.current_page', 2)
            ->has('users.data', 2));

        $this->get(route('admin.users.index', [
            'search' => 'inactive-staff', 'role' => 'cashier', 'status' => 'inactive', 'verification' => 'unverified',
        ]))->assertOk()->assertInertia(fn ($page) => $page->where('users.total', 1)
            ->where('users.data.0.id', $target->id)
            ->where('users.data.0.email', $target->email)
            ->where('users.data.0.isActive', false)
            ->where('users.data.0.isVerified', false)
            ->where('filters.role', 'cashier'));
    }

    public function test_anonymized_visitor_detail_hides_identity_and_free_text_but_keeps_activity_counts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $visitor->forceFill([
            'name' => 'Pengunjung Anonim',
            'email' => 'anon-private-identity@deleted.invalid',
            'phone' => null,
            'deactivated_at' => now(),
        ])->save();
        $cafe = Cafe::factory()->create();

        DB::table('reservations')->insert([
            'cafe_id' => $cafe->id, 'user_id' => $visitor->id, 'booking_code' => 'RES-ADMIN-DETAIL',
            'reservation_date' => today()->toDateString(), 'time_slot' => '10:00-12:00', 'guests' => 2,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('reviews')->insert([
            'cafe_id' => $cafe->id, 'user_id' => $visitor->id, 'rating' => 5,
            'content' => 'private free text must not be returned', 'moderation_pending_at' => now(),
            'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->get(route('admin.users.show', $visitor->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Users/Show')
                ->where('user.name', 'Pengunjung Anonim')
                ->where('user.email', null)
                ->where('user.isAnonymized', true)
                ->where('user.isActive', false)
                ->where('activity.orders', 0)
                ->where('activity.reservations', 1)
                ->where('activity.reviews', 1)
                ->where('recentActivity.1.status', 'Menunggu moderasi')
                ->missing('user.password')
                ->missing('user.cashier_pin')
                ->missing('user.remember_token')
                ->missing('recentActivity.0.content'))
            ->assertDontSee('anon-private-identity@deleted.invalid')
            ->assertDontSee('private free text must not be returned');
    }

    public function test_admin_cafe_list_filters_status_and_shows_actual_counts_without_store_code(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner', 'name' => 'Cafe Owner']);
        $cashier = User::factory()->create(['role' => 'cashier', 'cafe_id' => null]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['name' => 'Cafe Detail Test', 'is_open' => true]);
        $cashier->forceFill(['cafe_id' => $cafe->id])->save();
        $archivedCafe = Cafe::factory()->create(['name' => 'Archived Test Cafe', 'archived_at' => now(), 'is_open' => false]);

        DB::table('menu_items')->insert([
            'cafe_id' => $cafe->id, 'name' => 'Active Menu', 'price' => '20000.00', 'in_stock' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $visitorOrderId = $this->createOrder($cafe, $visitor, null, null, 'VIS-ADMIN-LIST');
        $this->createOrder($cafe, null, $cashier, null, 'POS-ADMIN-LIST');
        DB::table('reservations')->insert([
            'cafe_id' => $cafe->id, 'user_id' => $visitor->id, 'booking_code' => 'RES-ADMIN-LIST',
            'reservation_date' => today()->toDateString(), 'time_slot' => '12:00-14:00', 'guests' => 2,
            'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->get(route('admin.cafes.index', ['search' => 'Cafe Detail', 'status' => 'active', 'operation' => 'open']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Cafes/Index')
            ->where('cafes.total', 1)
            ->where('cafes.data.0.name', 'Cafe Detail Test')
            ->where('cafes.data.0.counts.menus', 1)
            ->where('cafes.data.0.counts.cashiers', 1)
            ->where('cafes.data.0.counts.orders', 2)
            ->where('cafes.data.0.counts.posTransactions', 1)
            ->where('cafes.data.0.counts.reservations', 1))
            ->assertDontSee('store_code');

        $this->get(route('admin.cafes.index', ['status' => 'archived']))
            ->assertOk()->assertInertia(fn ($page) => $page->where('cafes.total', 1)
            ->where('cafes.data.0.id', $archivedCafe->id)
            ->where('cafes.data.0.isArchived', true));

        $this->get(route('admin.cafes.show', $cafe->id))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Cafes/Show')
            ->where('cafe.id', $cafe->id)
            ->where('owner.name', 'Cafe Owner')
            ->where('owner.id', $owner->id)
            ->has('activity', 3)
            ->where('cafe.counts.orders', 2)
            ->missing('cafe.store_code'));

        $this->assertDatabaseHas('orders', ['id' => $visitorOrderId, 'user_id' => $visitor->id]);
    }

    public function test_all_non_admin_roles_are_denied_read_only_management_endpoints_and_idor_is_not_found(): void
    {
        foreach (['owner', 'cashier', 'visitor'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            if ($role === 'cashier') {
                $cafe = Cafe::factory()->create();
                $user->forceFill(['cafe_id' => $cafe->id, 'cashier_pin' => Hash::make('123456')])->save();
                $this->actingAsWithCashierSession($user)->get(route('admin.users.index'))->assertForbidden();
                $this->get(route('admin.cafes.index'))->assertForbidden();

                continue;
            }

            $this->actingAs($user)->get(route('admin.users.index'))->assertForbidden();
            $this->get(route('admin.cafes.index'))->assertForbidden();
        }

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($admin)->get(route('admin.users.show', 999999))->assertNotFound();
        $this->get(route('admin.cafes.show', 999999))->assertNotFound();
    }

    public function test_user_and_cafe_lists_do_not_issue_per_row_queries(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        User::factory()->count(25)->create(['role' => 'visitor']);
        Cafe::factory()->count(25)->create();
        $this->actingAsAdmin($admin);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $queries[] = $query->sql;
            }
        });

        $this->get(route('admin.users.index'))->assertOk();
        $userListQueryCount = count($queries);
        $userListQueries = $queries;
        $queries = [];
        $this->get(route('admin.cafes.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('cafes.total', 25)
                ->where('cafes.per_page', 20)
                ->has('cafes.data', 20));
        $cafeListQueryCount = count($queries);

        $this->assertLessThanOrEqual(4, $userListQueryCount, implode("\n", $userListQueries));
        $this->assertLessThanOrEqual(4, $cafeListQueryCount);
    }

    private function createOrder(Cafe $cafe, ?User $visitor, ?User $cashier, ?int $sessionId, string $code): int
    {
        return DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id,
            'user_id' => $visitor?->id,
            'cashier_id' => $cashier?->id,
            'pos_session_id' => $sessionId,
            'order_code' => $code,
            'order_type' => 'take-away',
            'status' => 'completed',
            'subtotal' => '25000.00',
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'total_amount' => '25000.00',
            'ordered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class VisitorOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_visitor_order_is_pending_priced_on_server_and_idempotent(): void
    {
        [$visitor, $cafe, $menu] = $this->fixture();
        $payload = $this->payload($cafe, $menu);

        $created = $this->actingAs($visitor)->postJson(route('visitor.orders.store'), [
            ...$payload, 'total' => 1, 'items' => [['menu_item_id' => $menu, 'quantity' => 2, 'price' => 1]],
        ])->assertCreated()->assertJsonPath('order.status', 'pending')
            ->assertJsonPath('order.paymentStatus', 'unpaid')
            ->assertJsonPath('order.totalMinor', 2200000);

        $orderId = $created->json('order.id');
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'user_id' => $visitor->id, 'total_amount' => '22000.00']);
        $this->assertDatabaseHas('order_items', ['order_id' => $orderId, 'unit_price' => '10000.00', 'quantity' => 2]);
        $this->assertDatabaseCount('payments', 0);

        DB::table('menu_items')->where('id', $menu)->update(['price' => '50000.00', 'archived_at' => now()]);
        $this->postJson(route('visitor.orders.store'), [
            ...$payload, 'items' => [['menu_item_id' => $menu, 'quantity' => 2]],
        ])->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('order.id', $orderId);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_order_rejects_unavailable_menu_and_inactive_owner(): void
    {
        [$visitor, $cafe, $menu] = $this->fixture();
        DB::table('menu_items')->where('id', $menu)->update(['archived_at' => now()]);
        $this->actingAs($visitor)->postJson(route('visitor.orders.store'), $this->payload($cafe, $menu))
            ->assertUnprocessable()->assertJsonValidationErrors('items');

        DB::table('menu_items')->where('id', $menu)->update(['archived_at' => null]);
        $cafe->owner->forceFill(['deactivated_at' => now()])->save();
        $this->postJson(route('visitor.orders.store'), $this->payload($cafe, $menu))->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_order_requires_verified_visitor_and_history_is_private(): void
    {
        [$visitor, $cafe, $menu] = $this->fixture();
        $orderId = $this->actingAs($visitor)->postJson(route('visitor.orders.store'), $this->payload($cafe, $menu))
            ->assertCreated()->json('order.id');

        $other = User::factory()->create(['role' => 'visitor']);
        $this->actingAs($other)->getJson(route('visitor.orders.show', $orderId))->assertNotFound();
        $this->getJson(route('visitor.orders.index'))->assertOk()->assertJsonCount(0, 'data');

        $unverified = User::factory()->unverified()->create(['role' => 'visitor']);
        $this->actingAs($unverified)->postJson(route('visitor.orders.store'), $this->payload($cafe, $menu))->assertForbidden();
        $this->actingAs($cafe->owner)->postJson(route('visitor.orders.store'), $this->payload($cafe, $menu))->assertForbidden();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_visitor_can_recover_an_uncertain_checkout_and_history_includes_server_payment_state(): void
    {
        [$visitor, $cafe, $menu] = $this->fixture();
        $reference = (string) Str::uuid();
        $payload = [...$this->payload($cafe, $menu), 'idempotency_key' => $reference];
        $orderId = $this->actingAs($visitor)->postJson(route('visitor.orders.store'), $payload)
            ->assertCreated()->json('order.id');

        $this->getJson(route('visitor.orders.recover', [
            'reference' => $reference,
            'cafe_id' => $cafe->id,
        ]))->assertOk()->assertJsonPath('order.id', $orderId)
            ->assertJsonPath('order.payment_status', null);

        $this->getJson(route('visitor.orders.index'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $orderId)
            ->assertJsonPath('data.0.cafe_name', $cafe->name)
            ->assertJsonPath('data.0.payment_status', null)
            ->assertJsonMissingPath('data.0.user_id')
            ->assertJsonMissingPath('data.0.note');

        $anotherVisitor = User::factory()->create(['role' => 'visitor']);
        $this->actingAs($anotherVisitor)->getJson(route('visitor.orders.recover', [
            'reference' => $reference,
            'cafe_id' => $cafe->id,
        ]))->assertNotFound();

        $this->actingAs($visitor)->getJson(route('visitor.orders.recover', [
            'reference' => (string) Str::uuid(),
            'cafe_id' => $cafe->id,
        ]))->assertNotFound();
    }

    public function test_order_modal_catalog_is_scoped_to_an_open_public_cafe_and_contains_available_data_only(): void
    {
        [$visitor, $cafe, $menu] = $this->fixture();
        $archivedMenu = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id, 'name' => 'Archived menu', 'price' => '12000.00',
            'in_stock' => true, 'archived_at' => now(),
        ]);
        $outOfStockMenu = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id, 'name' => 'Out of stock', 'price' => '15000.00',
            'in_stock' => false,
        ]);
        $zone = DB::table('table_zones')->insertGetId([
            'cafe_id' => $cafe->id, 'name' => 'Indoor', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cafe_tables')->insert([
            'zone_id' => $zone, 'table_number' => 'A1', 'capacity' => 4, 'status' => 'available',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($visitor)
            ->getJson(route('visitor.cafes.order-catalog', $cafe->id))
            ->assertOk()
            ->assertJsonCount(1, 'menuItems')
            ->assertJsonPath('menuItems.0.id', (string) $menu)
            ->assertJsonCount(1, 'tables')
            ->assertJsonMissingPath('menuItems.0.cafe_id')
            ->assertJsonMissingPath('tables.0.zone_id')
            ->assertJsonMissing(['id' => (string) $archivedMenu])
            ->assertJsonMissing(['id' => (string) $outOfStockMenu]);

        $cashier = User::factory()->create(['role' => 'cashier', 'cafe_id' => $cafe->id]);
        $this->actingAs($cashier)->getJson(route('visitor.cafes.order-catalog', $cafe->id))->assertUnauthorized();

        DB::table('cafes')->where('id', $cafe->id)->update(['suspended_at' => now()]);
        $this->actingAs($visitor)->getJson(route('visitor.cafes.order-catalog', $cafe->id))->assertNotFound();

    }

    public function test_order_history_keeps_server_pagination_and_private_user_scope(): void
    {
        [$visitor, $cafe] = $this->fixture();
        for ($index = 0; $index < 16; $index++) {
            DB::table('orders')->insert([
                'cafe_id' => $cafe->id,
                'user_id' => $visitor->id,
                'order_code' => 'HISTORY-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT),
                'order_type' => 'take-away',
                'status' => 'completed',
                'subtotal' => 1000,
                'total_amount' => 1000,
                'ordered_at' => now()->subMinutes($index),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->actingAs($visitor)->getJson(route('visitor.orders.index', ['page' => 1]))
            ->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('per_page', 15)
            ->assertJsonPath('total', 16)->assertJsonPath('data.0.cafe_name', $cafe->name);
        $this->getJson(route('visitor.orders.index', ['page' => 2]))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('current_page', 2);

        $anotherVisitor = User::factory()->create(['role' => 'visitor']);
        $this->actingAs($anotherVisitor)->getJson(route('visitor.orders.index'))
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('total', 0);
    }

    /** @return array{User, Cafe, int} */
    private function fixture(): array
    {
        config(['pos.tax_basis_points' => '1000']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['is_open' => true]);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $menu = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id, 'name' => 'Kopi Visitor', 'price' => '10000.00', 'in_stock' => true,
        ]);

        return [$visitor, $cafe, $menu];
    }

    /** @return array<string, mixed> */
    private function payload(Cafe $cafe, int $menu): array
    {
        return [
            'cafe_id' => $cafe->id, 'idempotency_key' => (string) Str::uuid(),
            'payment_method' => 'cash_on_site', 'order_type' => 'take-away',
            'items' => [['menu_item_id' => $menu, 'quantity' => 2]],
        ];
    }
}

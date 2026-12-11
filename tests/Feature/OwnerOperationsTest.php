<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OwnerOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_resaving_existing_table_preserves_created_at_timestamp(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => 'CF-TBL01',
        ]);

        $cafe = Cafe::factory()->create([
            'owner_id' => $owner->id,
            'store_code' => 'CF-TBL01',
        ]);

        $owner->update(['cafe_id' => $cafe->id]);

        $originalCreatedAt = now()->subDays(5)->startOfSecond();

        $zoneId = DB::table('table_zones')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Indoor',
            'description' => null,
            'created_at' => $originalCreatedAt,
            'updated_at' => $originalCreatedAt,
        ]);

        $tableId = DB::table('cafe_tables')->insertGetId([
            'zone_id' => $zoneId,
            'table_number' => '7',
            'capacity' => 2,
            'status' => 'available',
            'qr_active' => true,
            'created_at' => $originalCreatedAt,
            'updated_at' => $originalCreatedAt,
        ]);

        $this->travel(10)->minutes();

        $this->actingAs($owner)
            ->post(route('owner.tables.store'), [
                'table_number' => '7',
                'capacity' => 6,
                'zone_name' => 'Indoor',
                'status' => 'occupied',
            ])
            ->assertRedirect();

        $updatedTable = DB::table('cafe_tables')->where('id', $tableId)->first();

        $this->assertNotNull($updatedTable);
        $this->assertSame(6, (int) $updatedTable->capacity);
        $this->assertSame('occupied', $updatedTable->status);
        $this->assertSame(
            $originalCreatedAt->toDateTimeString(),
            (string) $updatedTable->created_at
        );
        $this->assertNotSame(
            $originalCreatedAt->toDateTimeString(),
            (string) $updatedTable->updated_at
        );
    }

    public function test_owner_can_create_assign_and_delete_work_shifts(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => 'CF-SHF01',
        ]);

        $cafe = Cafe::factory()->create([
            'owner_id' => $owner->id,
            'store_code' => 'CF-SHF01',
        ]);

        $owner->update(['cafe_id' => $cafe->id]);

        $cashier = User::factory()->create([
            'role' => 'cashier',
            'cafe_id' => $cafe->id,
            'store_code' => $cafe->store_code,
            'staff_code' => 'KSR-01',
        ]);

        $startsAt = now()->startOfWeek()->addDay()->setTime(8, 0)->format('Y-m-d\TH:i');
        $endsAt = now()->startOfWeek()->addDay()->setTime(16, 0)->format('Y-m-d\TH:i');

        $this->actingAs($owner)
            ->post(route('owner.schedules.shifts.store'), [
                'name' => 'Shift Pagi',
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => 'scheduled',
            ])
            ->assertRedirect();

        $shift = DB::table('work_shifts')
            ->where('cafe_id', $cafe->id)
            ->where('name', 'Shift Pagi')
            ->first();

        $this->assertNotNull($shift);

        $this->actingAs($owner)
            ->post(route('owner.schedules.assignments.store', $shift->id), [
                'user_id' => $cashier->id,
                'position' => 'Head Barista',
                'attendance_status' => 'scheduled',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('shift_assignments', [
            'shift_id' => $shift->id,
            'user_id' => $cashier->id,
            'position' => 'Head Barista',
        ]);

        $this->actingAs($owner)
            ->delete(route('owner.schedules.assignments.destroy', [
                'shiftId' => $shift->id,
                'userId' => $cashier->id,
            ]))
            ->assertRedirect();

        $this->assertDatabaseMissing('shift_assignments', [
            'shift_id' => $shift->id,
            'user_id' => $cashier->id,
        ]);

        $this->actingAs($owner)
            ->delete(route('owner.schedules.shifts.destroy', $shift->id))
            ->assertRedirect();

        $this->assertDatabaseMissing('work_shifts', [
            'id' => $shift->id,
        ]);
    }

    public function test_owner_can_create_update_status_and_delete_devices(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => 'CF-DEV01',
        ]);

        $cafe = Cafe::factory()->create([
            'owner_id' => $owner->id,
            'store_code' => 'CF-DEV01',
        ]);

        $owner->update(['cafe_id' => $cafe->id]);

        $this->actingAs($owner)
            ->post(route('owner.devices.store'), [
                'name' => 'Printer Kasir Utama',
                'device_type' => 'printer',
                'connectivity' => 'Wi-Fi / LAN',
                'serial_number' => 'SN-001',
                'status' => 'online',
            ])
            ->assertRedirect();

        $device = DB::table('devices')
            ->where('cafe_id', $cafe->id)
            ->where('name', 'Printer Kasir Utama')
            ->first();

        $this->assertNotNull($device);
        $this->assertSame('online', $device->status);

        $this->actingAs($owner)
            ->patch(route('owner.devices.status', $device->id), [
                'status' => 'offline',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('devices', [
            'id' => $device->id,
            'status' => 'offline',
        ]);

        $this->actingAs($owner)
            ->delete(route('owner.devices.destroy', $device->id))
            ->assertRedirect();

        $this->assertDatabaseMissing('devices', [
            'id' => $device->id,
        ]);
    }

    public function test_owner_cannot_manage_another_cafes_shift_or_device(): void
    {
        $ownerA = User::factory()->create([
            'role' => 'owner',
            'store_code' => 'CF-AAA01',
        ]);

        $cafeA = Cafe::factory()->create([
            'owner_id' => $ownerA->id,
            'store_code' => 'CF-AAA01',
        ]);
        $cafeB = Cafe::factory()->create(['store_code' => 'CF-BBB02']);

        $ownerA->update(['cafe_id' => $cafeA->id]);

        $shiftBId = DB::table('work_shifts')->insertGetId([
            'cafe_id' => $cafeB->id,
            'name' => 'Shift B',
            'starts_at' => now(),
            'ends_at' => now()->addHours(8),
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $deviceBId = DB::table('devices')->insertGetId([
            'cafe_id' => $cafeB->id,
            'name' => 'Tablet B',
            'device_type' => 'tablet',
            'status' => 'online',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($ownerA)
            ->delete(route('owner.schedules.shifts.destroy', $shiftBId))
            ->assertNotFound();

        $this->actingAs($ownerA)
            ->patch(route('owner.devices.status', $deviceBId), ['status' => 'offline'])
            ->assertNotFound();

        $this->actingAs($ownerA)
            ->delete(route('owner.devices.destroy', $deviceBId))
            ->assertNotFound();
    }

    public function test_owner_cannot_delete_another_cafes_menu_item_or_table_by_id(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $otherCafe = Cafe::factory()->create();
        $menuItem = DB::table('menu_items')->insertGetId([
            'cafe_id' => $otherCafe->id,
            'name' => 'Cold Brew',
            'price' => 20000,
        ]);
        $zone = DB::table('table_zones')->insertGetId([
            'cafe_id' => $otherCafe->id,
            'name' => 'Indoor',
        ]);
        $table = DB::table('cafe_tables')->insertGetId([
            'zone_id' => $zone,
            'table_number' => '01',
            'capacity' => 2,
        ]);

        $this->actingAs($owner)
            ->delete(route('owner.menu.destroy', $menuItem), ['cafe_id' => $cafe->id])
            ->assertNotFound();
        $this->delete(route('owner.tables.destroy', $table), ['cafe_id' => $cafe->id])
            ->assertNotFound();

        $this->assertDatabaseHas('menu_items', ['id' => $menuItem, 'cafe_id' => $otherCafe->id]);
        $this->assertDatabaseHas('cafe_tables', ['id' => $table, 'zone_id' => $zone]);
    }

    public function test_owner_cannot_archive_cafe_with_a_pending_visitor_order(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        DB::table('orders')->insert([
            'cafe_id' => $cafe->id,
            'order_code' => 'OWNER-PENDING-ARCHIVE',
            'order_type' => 'take-away',
            'status' => 'pending',
            'subtotal' => '10.00',
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'total_amount' => '10.00',
            'ordered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)->post(route('owner.cafe.archive'))->assertSessionHasErrors('cafe');

        $this->assertNull($cafe->fresh()->archived_at);
    }
}

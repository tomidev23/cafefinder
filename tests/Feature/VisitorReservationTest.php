<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class VisitorReservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reservation_uses_saved_hours_and_capacity_and_prevents_double_booking(): void
    {
        [$visitor, $cafe, $table, $date] = $this->fixture();
        $payload = $this->payload($cafe, $table, $date);

        $created = $this->actingAs($visitor)->postJson(route('visitor.reservations.store'), $payload)
            ->assertCreated()->assertJsonPath('reservation.status', 'pending');
        $reservationId = $created->json('reservation.id');
        $this->postJson(route('visitor.reservations.store'), $payload)
            ->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('reservation.id', $reservationId);
        $this->assertDatabaseCount('reservations', 1);

        $secondVisitor = User::factory()->create(['role' => 'visitor']);
        $this->actingAs($secondVisitor)->postJson(route('visitor.reservations.store'), $this->payload($cafe, $table, $date))
            ->assertUnprocessable()->assertJsonValidationErrors('table_id');
        $this->postJson(route('visitor.reservations.store'), [
            ...$this->payload($cafe, $table, $date), 'guests' => 5,
        ])->assertUnprocessable()->assertJsonValidationErrors('table_id');
        $this->postJson(route('visitor.reservations.store'), [
            ...$this->payload($cafe, $table, $date), 'time_slot' => '09:00-11:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('time_slot');
        $this->assertDatabaseCount('reservations', 1);
    }

    public function test_reservations_are_private_and_management_is_tenant_scoped(): void
    {
        [$visitor, $cafe, $table, $date] = $this->fixture();
        $reservationId = $this->actingAs($visitor)->postJson(route('visitor.reservations.store'), $this->payload($cafe, $table, $date))
            ->assertCreated()->json('reservation.id');

        $other = User::factory()->create(['role' => 'visitor']);
        $this->actingAs($other)->getJson(route('visitor.reservations.show', $reservationId))->assertNotFound();
        $this->getJson(route('visitor.reservations.index'))->assertOk()->assertJsonCount(0, 'data');

        $cashier = User::factory()->for($cafe, 'cafe')->create([
            'role' => 'cashier', 'cashier_pin' => Hash::make('123456'), 'pos_permissions' => [],
        ]);
        $this->actingAsWithCashierSession($cashier)->patchJson(route('cafe.reservations.update', $reservationId), [
            'status' => 'confirmed',
        ])->assertForbidden();

        $cashier->update(['pos_permissions' => ['reservations']]);
        $this->actingAsWithCashierSession($cashier->fresh())->patchJson(route('cafe.reservations.update', $reservationId), [
            'status' => 'confirmed',
        ])->assertOk()->assertJsonPath('reservation.status', 'confirmed');

        $otherOwner = User::factory()->create(['role' => 'owner']);
        Cafe::factory()->for($otherOwner, 'owner')->create();
        $this->actingAs($otherOwner)->patchJson(route('cafe.reservations.update', $reservationId), [
            'status' => 'rejected',
        ])->assertNotFound();
        $this->actingAs($cafe->owner)->postJson(route('owner.cafe.archive'))->assertUnprocessable();
    }

    public function test_archived_cafe_and_inactive_owner_cannot_receive_reservations(): void
    {
        [$visitor, $cafe, $table, $date] = $this->fixture();
        $cafe->forceFill(['archived_at' => now()])->save();
        $this->actingAs($visitor)->postJson(route('visitor.reservations.store'), $this->payload($cafe, $table, $date))
            ->assertUnprocessable();
        $cafe->forceFill(['archived_at' => null])->save();
        $cafe->owner->forceFill(['deactivated_at' => now()])->save();
        $this->postJson(route('visitor.reservations.store'), $this->payload($cafe, $table, $date))
            ->assertUnprocessable();
        $this->assertDatabaseCount('reservations', 0);
    }

    public function test_reservation_history_keeps_fifteen_item_pagination_and_private_user_scope(): void
    {
        [$visitor, $cafe] = $this->fixture();
        for ($index = 0; $index < 16; $index++) {
            DB::table('reservations')->insert([
                'cafe_id' => $cafe->id,
                'user_id' => $visitor->id,
                'booking_code' => 'HISTORY-'.Str::uuid(),
                'reservation_date' => today()->addDays(1 + $index)->toDateString(),
                'time_slot' => '10:00-12:00',
                'guests' => 2,
                'status' => 'confirmed',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->actingAs($visitor)->getJson(route('visitor.reservations.index', ['page' => 1]))
            ->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('per_page', 15)
            ->assertJsonPath('total', 16)->assertJsonPath('data.0.cafe_name', $cafe->name);
        $this->getJson(route('visitor.reservations.index', ['page' => 2]))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('current_page', 2)
            ->assertJsonMissingPath('data.0.user_id');

        $anotherVisitor = User::factory()->create(['role' => 'visitor']);
        $this->actingAs($anotherVisitor)->getJson(route('visitor.reservations.index'))
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('total', 0);
    }

    /** @return array{User, Cafe, int, string} */
    private function fixture(): array
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $zone = DB::table('table_zones')->insertGetId(['cafe_id' => $cafe->id, 'name' => 'Indoor']);
        $table = DB::table('cafe_tables')->insertGetId([
            'zone_id' => $zone, 'table_number' => '01', 'capacity' => 4, 'status' => 'available',
        ]);
        $date = today()->addDays(2);
        DB::table('cafe_operating_hours')->insert([
            'cafe_id' => $cafe->id, 'weekday' => $date->dayOfWeek,
            'opens_at' => '10:00', 'closes_at' => '18:00',
        ]);

        return [$visitor, $cafe, $table, $date->toDateString()];
    }

    /** @return array<string, mixed> */
    private function payload(Cafe $cafe, int $table, string $date): array
    {
        return [
            'cafe_id' => $cafe->id, 'table_id' => $table,
            'reservation_date' => $date, 'time_slot' => '10:00-12:00',
            'guests' => 2, 'idempotency_key' => (string) Str::uuid(),
        ];
    }
}

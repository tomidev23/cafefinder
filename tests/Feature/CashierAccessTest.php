<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CashierAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_can_sign_in_with_store_staff_code_and_pin(): void
    {
        $cashier = $this->createCashier();

        $response = $this->post(route('login.cashier'), [
            'store_code' => $cashier->store_code,
            'staff' => 'CSR-001',
            'pin' => '738291',
        ]);

        $this->assertAuthenticatedAs($cashier);
        $response->assertRedirect(route('pos'));
    }

    public function test_cashier_login_rejects_an_invalid_pin(): void
    {
        $cashier = $this->createCashier();

        $response = $this->post(route('login.cashier'), [
            'store_code' => $cashier->store_code,
            'staff' => 'CSR-001',
            'pin' => '000000',
        ]);

        $this->assertGuest();
        $response->assertSessionHasErrors('pin');
    }

    public function test_cashier_cannot_login_using_another_cafes_store_code(): void
    {
        $cafe = Cafe::factory()->create([
            'store_code' => 'CF-LOGIN01',
        ]);
        $otherCafe = Cafe::factory()->create([
            'store_code' => 'CF-LOGIN02',
        ]);
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-LOGIN',
            'store_code' => $otherCafe->store_code,
            'cashier_pin' => Hash::make('123456'),
        ]);

        $this->post(route('login.cashier'), [
            'store_code' => $cafe->store_code,
            'staff' => $cashier->staff_code,
            'pin' => '123456',
        ])->assertSessionHasErrors('pin');

        $this->assertGuest();
    }

    public function test_owner_can_register_a_cashier_who_can_then_access_pos(): void
    {
        $cafe = Cafe::factory()->create([
            'store_code' => 'CF-OWNER01',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $cafe->store_code,
        ]);

        $response = $this->actingAs($owner)
            ->from('/dashboard/owner?view=cashierStaff')
            ->post(route('owner.cashiers.store'), [
                'name' => 'Nadia Savira',
                'email' => 'nadia@artisanroastery.id',
                'phone' => '081234567890',
                'pin' => '529104',
                'shift' => 'Sore (15.00 – 23.00)',
                'privileges' => ['transactions', 'receipt'],
            ]);

        $response->assertRedirect('/dashboard/owner?view=cashierStaff');

        $cashier = User::query()
            ->where('email', 'nadia@artisanroastery.id')
            ->firstOrFail();

        $this->assertSame('cashier', $cashier->role);
        $this->assertSame($cafe->store_code, $cashier->store_code);
        $this->assertNotNull($cashier->staff_code);
        $this->assertTrue(Hash::check('529104', $cashier->cashier_pin));
        $this->assertSame(['transactions', 'receipt'], $cashier->pos_permissions);

        $this->post(route('logout'));
        $this->assertGuest();

        $this->post(route('login.cashier'), [
            'store_code' => $cafe->store_code,
            'staff' => $cashier->staff_code,
            'pin' => '529104',
        ])->assertRedirect(route('pos'));

        $this->assertAuthenticatedAs($cashier);
        $this->get(route('pos'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('store.code', $cafe->store_code));
    }

    #[DataProvider('invalidOwnerStoreCodes')]
    public function test_owner_without_a_matching_cafe_cannot_create_cashier(?string $storeCode): void
    {
        Cafe::factory()->create([
            'store_code' => 'ART-88',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $storeCode,
        ]);

        $this->actingAs($owner)
            ->post(route('owner.cashiers.store'), [
                'name' => 'Unauthorized Cashier',
                'email' => 'unauthorized-cashier@example.com',
                'pin' => '123456',
                'store_code' => 'ART-88',
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('users', [
            'email' => 'unauthorized-cashier@example.com',
        ]);
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function invalidOwnerStoreCodes(): array
    {
        return [
            'unassigned' => [null],
            'empty' => [''],
            'unknown' => ['CF-MISSING'],
        ];
    }

    #[DataProvider('invalidOwnerStoreCodes')]
    public function test_owner_without_a_matching_cafe_cannot_update_cashier(?string $storeCode): void
    {
        $cafe = Cafe::factory()->create([
            'store_code' => 'ART-88',
        ]);
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-ART',
            'store_code' => $cafe->store_code,
            'shift' => 'Pagi',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $storeCode,
        ]);

        $this->actingAs($owner)
            ->patch(route('owner.cashiers.shift', $cashier->staff_code), [
                'shift' => 'Sore',
            ])
            ->assertNotFound();

        $this->assertSame('Pagi', $cashier->fresh()->shift);
    }

    #[DataProvider('invalidOwnerStoreCodes')]
    public function test_owner_without_a_matching_cafe_cannot_delete_cashier(?string $storeCode): void
    {
        $cafe = Cafe::factory()->create([
            'store_code' => 'ART-88',
        ]);
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-ART',
            'store_code' => $cafe->store_code,
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $storeCode,
        ]);

        $this->actingAs($owner)
            ->delete(route('owner.cashiers.destroy', $cashier->staff_code))
            ->assertNotFound();

        $this->assertDatabaseHas('users', [
            'id' => $cashier->id,
            'store_code' => $cafe->store_code,
        ]);
    }

    public function test_owner_can_register_a_cashier_without_a_stored_shift(): void
    {
        $cafe = Cafe::factory()->create([
            'store_code' => 'CF-OWNER02',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $cafe->store_code,
        ]);

        $this->actingAs($owner)
            ->post(route('owner.cashiers.store'), [
                'name' => 'Rafi Nugraha',
                'email' => 'rafi@artisanroastery.id',
                'pin' => '529104',
                'privileges' => ['transactions'],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('users', [
            'email' => 'rafi@artisanroastery.id',
            'role' => 'cashier',
            'shift' => null,
        ]);
    }

    public function test_owner_can_create_cashier_only_for_its_assigned_cafe(): void
    {
        $assignedCafe = Cafe::factory()->create([
            'store_code' => 'CF-OWNER03',
        ]);
        $otherCafe = Cafe::factory()->create([
            'store_code' => 'CF-OWNER04',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $assignedCafe->store_code,
        ]);

        $this->actingAs($owner)
            ->post(route('owner.cashiers.store'), [
                'name' => 'Assigned Cafe Cashier',
                'email' => 'assigned-cafe-cashier@example.com',
                'pin' => '123456',
                'store_code' => $otherCafe->store_code,
                'role' => 'admin',
            ])
            ->assertRedirect();

        $cashier = User::query()
            ->where('email', 'assigned-cafe-cashier@example.com')
            ->firstOrFail();

        $this->assertSame('cashier', $cashier->role);
        $this->assertSame($assignedCafe->store_code, $cashier->store_code);
    }

    public function test_owner_cashier_list_contains_only_its_assigned_cafe(): void
    {
        $assignedCafe = Cafe::factory()->create([
            'store_code' => 'CF-OWNER05',
        ]);
        $otherCafe = Cafe::factory()->create([
            'store_code' => 'CF-OWNER06',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $assignedCafe->store_code,
        ]);
        User::factory()->create([
            'role' => 'cashier',
            'name' => 'Assigned Cafe Cashier',
            'staff_code' => 'CSR-101',
            'store_code' => $assignedCafe->store_code,
        ]);
        User::factory()->create([
            'role' => 'cashier',
            'name' => 'Other Cafe Cashier',
            'staff_code' => 'CSR-102',
            'store_code' => $otherCafe->store_code,
        ]);

        $this->actingAs($owner)
            ->get(route('dashboard.role', [
                'role' => 'owner',
                'store_code' => $otherCafe->store_code,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('cashiers', 1)
                ->where('cashiers.0.name', 'Assigned Cafe Cashier'));
    }

    public function test_owner_cannot_update_cashier_from_another_cafe(): void
    {
        $assignedCafe = Cafe::factory()->create([
            'store_code' => 'CF-OWNER07',
        ]);
        $otherCafe = Cafe::factory()->create([
            'store_code' => 'CF-OWNER08',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $assignedCafe->store_code,
        ]);
        $otherCashier = User::factory()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-108',
            'store_code' => $otherCafe->store_code,
            'shift' => 'Pagi',
        ]);

        $this->actingAs($owner)
            ->patch(route('owner.cashiers.shift', $otherCashier->staff_code), [
                'shift' => 'Sore',
                'store_code' => $otherCafe->store_code,
            ])
            ->assertNotFound();

        $this->assertSame('Pagi', $otherCashier->fresh()->shift);
    }

    public function test_owner_cannot_delete_cashier_from_another_cafe(): void
    {
        $assignedCafe = Cafe::factory()->create([
            'store_code' => 'CF-OWNER09',
        ]);
        $otherCafe = Cafe::factory()->create([
            'store_code' => 'CF-OWNER10',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $assignedCafe->store_code,
        ]);
        $otherCashier = User::factory()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-110',
            'store_code' => $otherCafe->store_code,
        ]);

        $this->actingAs($owner)
            ->delete(route('owner.cashiers.destroy', $otherCashier->staff_code), [
                'store_code' => $otherCafe->store_code,
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('users', [
            'id' => $otherCashier->id,
            'store_code' => $otherCafe->store_code,
        ]);
    }

    public function test_owner_can_delete_cashier_from_its_assigned_cafe(): void
    {
        $cafe = Cafe::factory()->create([
            'store_code' => 'CF-OWNER11',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $cafe->store_code,
        ]);
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-111',
            'store_code' => $cafe->store_code,
        ]);

        $this->actingAs($owner)
            ->delete(route('owner.cashiers.destroy', $cashier->staff_code))
            ->assertRedirect();

        $this->assertDatabaseMissing('users', [
            'id' => $cashier->id,
        ]);
    }

    #[DataProvider('invalidPosAssignments')]
    public function test_pos_rejects_owner_or_cashier_without_a_matching_cafe(string $role, ?string $storeCode): void
    {
        Cafe::factory()->create([
            'store_code' => 'ART-88',
            'name' => 'Default Tenant Cafe',
        ]);
        $user = User::factory()->create([
            'role' => $role,
            'store_code' => $storeCode,
        ]);

        $this->actingAs($user)
            ->get(route('pos'))
            ->assertNotFound();
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function invalidPosAssignments(): array
    {
        return [
            'unassigned owner' => ['owner', null],
            'unassigned cashier' => ['cashier', null],
            'owner with unknown store' => ['owner', 'CF-MISSING'],
            'cashier with unknown store' => ['cashier', 'CF-MISSING'],
        ];
    }

    public function test_cashier_pos_only_receives_menu_from_its_assigned_cafe(): void
    {
        $assignedCafe = Cafe::factory()->create([
            'store_code' => 'CF-POS001',
            'name' => 'Assigned Cafe',
        ]);
        $otherCafe = Cafe::factory()->create([
            'store_code' => 'CF-POS002',
            'name' => 'Other Cafe',
        ]);
        $this->createMenuItem($assignedCafe, 'Assigned Cafe Menu');
        $this->createMenuItem($otherCafe, 'Other Cafe Menu');
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'store_code' => $assignedCafe->store_code,
        ]);

        $this->actingAs($cashier)
            ->get(route('pos'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('store.code', $assignedCafe->store_code)
                ->has('posData.posProducts', 1)
                ->where('posData.posProducts.0.name', 'Assigned Cafe Menu'));
    }

    public function test_non_owner_cannot_register_a_cashier(): void
    {
        $visitor = User::factory()->create(['role' => 'visitor']);

        $this->actingAs($visitor)
            ->post(route('owner.cashiers.store'), [
                'name' => 'Tidak Berhak',
                'email' => 'tidak-berhak@example.com',
                'pin' => '123456',
                'shift' => 'Pagi (07.00 – 15.00)',
            ])
            ->assertForbidden();
    }

    private function createCashier(): User
    {
        $cafe = Cafe::factory()->create([
            'store_code' => 'CF-CASH01',
        ]);

        return User::factory()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-001',
            'store_code' => $cafe->store_code,
            'cashier_pin' => Hash::make('738291'),
            'shift' => 'Pagi (07.00 – 15.00)',
        ]);
    }

    private function createMenuItem(Cafe $cafe, string $name): void
    {
        $categoryId = DB::table('menu_categories')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Menu',
            'slug' => 'menu',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('menu_items')->insert([
            'cafe_id' => $cafe->id,
            'category_id' => $categoryId,
            'name' => $name,
            'price' => 25000,
            'in_stock' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

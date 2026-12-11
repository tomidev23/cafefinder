<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PosAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['owner', 200])]
    #[TestWith(['cashier', 200])]
    #[TestWith(['visitor', 403])]
    #[TestWith(['admin', 403])]
    public function test_pos_access_is_scoped_by_role(string $role, int $expectedStatus): void
    {
        $user = User::factory()->create([
            'role' => $role,
            'cashier_pin' => $role === 'cashier' ? Hash::make('738291') : null,
            'pos_permissions' => ['transactions'],
        ]);
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create(['store_code' => 'CF-POLICY']);

        if ($role === 'owner') {
            $cafe->owner()->associate($user)->save();
        } elseif ($role === 'cashier') {
            $user->cafe()->associate($cafe)->save();
        }

        ($role === 'admin' ? $this->actingAsAdmin($user) : $this->actingAsWithCashierSession($user))
            ->get(route('pos'))->assertStatus($expectedStatus);
    }

    public function test_guest_is_redirected_to_login_for_pos(): void
    {
        $this->get(route('pos'))->assertRedirect(route('login'));
    }

    public function test_cashier_session_without_pin_fingerprint_requires_reauthentication(): void
    {
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create(['store_code' => 'CF-POLICY']);
        $cashier = $this->createCashier($cafe, ['transactions']);

        $this->actingAs($cashier)->get(route('pos'))
            ->assertRedirect(route('login', ['role' => 'cashier']));
        $this->assertGuest();
    }

    #[TestWith([null])]
    #[TestWith([[]])]
    #[TestWith([['void']])]
    #[TestWith([['legacy_permission', true, ['transactions']]])]
    #[TestWith([['transactions' => true]])]
    public function test_cashier_without_an_effective_permission_is_denied(?array $permissions): void
    {
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create(['store_code' => 'CF-POLICY']);
        $cashier = $this->createCashier($cafe, $permissions);

        $this->actingAsWithCashierSession($cashier)
            ->get(route('pos', ['privileges' => ['transactions']]))
            ->assertForbidden();
    }

    public function test_pos_gate_allows_only_known_grants_for_the_assigned_cashier(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $otherCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create();
        $cashier = $this->createCashier($cafe, ['receipt', 'transactions', 'void', 'legacy_permission', 123]);
        $gate = Gate::forUser($cashier);

        $this->assertTrue($gate->allows('viewPos', $cafe));
        $this->assertTrue($gate->allows('usePosPermission', [$cafe, 'receipt']));
        $this->assertTrue($gate->allows('usePosPermission', [$cafe, 'transactions']));
        foreach (['discounts', 'cash_drawer', 'reports', 'void', 'legacy_permission'] as $permission) {
            $this->assertFalse($gate->allows('usePosPermission', [$cafe, $permission]));
        }

        $this->assertFalse($gate->allows('viewPos', $otherCafe));
        $this->assertFalse($gate->allows('usePosPermission', [$otherCafe, 'transactions']));
        $this->assertTrue(Gate::forUser($owner)->allows('viewPos', $cafe));
        $this->assertFalse(Gate::forUser($owner)->allows('viewPos', $otherCafe));
        $this->assertFalse(Gate::forUser($owner)->allows('usePosPermission', [$cafe, 'transactions']));
    }

    public function test_pos_held_orders_require_the_transactions_permission_and_correct_tenant(): void
    {
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create(['store_code' => 'CF-HOLD']);
        $otherCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create(['store_code' => 'CF-OTHER']);
        $transactionsCashier = $this->createCashier($cafe, ['transactions']);
        $receiptCashier = $this->createCashier($cafe, ['receipt']);

        foreach ([$cafe, $otherCafe] as $store) {
            DB::table('orders')->insert([
                'cafe_id' => $store->id,
                'cashier_id' => $transactionsCashier->id,
                'order_code' => 'HELD-'.$store->store_code,
                'order_type' => 'dine-in',
                'status' => 'held',
                'subtotal' => 20000,
                'total_amount' => 20000,
                'note' => 'Internal note',
            ]);
        }

        $url = route('pos', ['cafe_id' => $otherCafe->id, 'store_code' => $otherCafe->store_code]);
        $this->actingAsWithCashierSession($transactionsCashier)->get($url)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('store.code', $cafe->store_code)
                ->missing('posData.initialHeldOrders'));
        $heldUrl = route('pos.held.index', ['cafe_id' => $otherCafe->id, 'store_code' => $otherCafe->store_code]);
        $this->getJson($heldUrl)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.orderCode', 'HELD-CF-HOLD')
            ->assertJsonMissingPath('data.0.cashier_id')
            ->assertJsonMissingPath('data.0.note');

        $this->actingAsWithCashierSession($receiptCashier)->getJson($heldUrl)->assertForbidden();
    }

    #[TestWith(['void'])]
    #[TestWith(['unknown'])]
    public function test_owner_cannot_assign_reserved_or_unknown_permissions(string $permission): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        Cafe::factory()->for($owner, 'owner')->create(['store_code' => 'CF-POLICY']);

        $this->actingAs($owner)->post(route('owner.cashiers.store'), [
            'name' => 'New Cashier',
            'email' => 'new-cashier@example.com',
            'pin' => '012345',
            'privileges' => ['transactions', $permission],
        ])->assertSessionHasErrors('privileges.1');

        $this->assertDatabaseMissing('users', ['email' => 'new-cashier@example.com']);
    }

    /** @param array<array-key, mixed>|null $permissions */
    private function createCashier(Cafe $cafe, ?array $permissions): User
    {
        return User::factory()->for($cafe, 'cafe')->create([
            'role' => 'cashier',
            'cashier_pin' => Hash::make('738291'),
            'pos_permissions' => $permissions,
        ]);
    }
}

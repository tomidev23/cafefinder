<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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
        $this->assertFalse($cashier->fresh()->hasVerifiedEmail());
        $this->get(route('pos'))->assertOk();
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
        $response->assertSessionHasErrors(['pin' => 'Kode gerai, kode staf, atau PIN tidak valid.'])
            ->assertSessionMissingInput('pin');
    }

    public function test_unknown_staff_and_email_alias_receive_the_same_error_as_a_wrong_pin(): void
    {
        $cashier = $this->createCashier();

        foreach (['CSR-UNKNOWN', $cashier->email] as $staff) {
            $this->post(route('login.cashier'), [
                'store_code' => $cashier->store_code,
                'staff' => $staff,
                'pin' => '738291',
            ])->assertSessionHasErrors(['pin' => 'Kode gerai, kode staf, atau PIN tidak valid.'])
                ->assertSessionMissingInput('pin');
        }

        $this->assertGuest();
    }

    public function test_cashier_identity_limit_applies_across_ips_and_expires(): void
    {
        Sleep::fake();
        $this->freezeTime();
        $cashier = $this->createCashier();
        $credentials = [
            'store_code' => strtolower($cashier->store_code),
            'staff' => strtolower($cashier->staff_code),
            'pin' => '000000',
        ];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => "192.0.2.{$attempt}"])
                ->post(route('login.cashier'), $credentials)
                ->assertSessionHasErrors(['pin' => 'Kode gerai, kode staf, atau PIN tidak valid.']);
        }

        $credentials['pin'] = '738291';
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.6'])
            ->post(route('login.cashier'), $credentials)
            ->assertSessionHasErrors(['pin' => __('auth.throttle', ['seconds' => 60, 'minutes' => 1])])
            ->assertSessionMissingInput('pin');
        $this->assertGuest();

        $this->travel(61)->seconds();

        $this->post(route('login.cashier'), $credentials)->assertRedirect(route('pos'));
        $this->assertAuthenticatedAs($cashier);
    }

    public function test_cashier_ip_limit_applies_across_different_staff_and_stores(): void
    {
        Sleep::fake();
        $this->freezeTime();
        $cashier = $this->createCashier();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);

        for ($attempt = 1; $attempt <= 30; $attempt++) {
            $this->post(route('login.cashier'), [
                'store_code' => "CF-ATTEMPT-{$attempt}",
                'staff' => "CSR-ATTEMPT-{$attempt}",
                'pin' => '000000',
            ])->assertSessionHasErrors(['pin' => 'Kode gerai, kode staf, atau PIN tidak valid.']);
        }

        $this->post(route('login.cashier'), [
            'store_code' => $cashier->store_code,
            'staff' => $cashier->staff_code,
            'pin' => '738291',
        ])->assertSessionHasErrors(['pin' => __('auth.throttle', ['seconds' => 60, 'minutes' => 1])])
            ->assertSessionMissingInput('pin');
        $this->assertGuest();
    }

    public function test_cashier_pin_is_redacted_from_unexpected_debug_responses(): void
    {
        config(['app.debug' => true]);
        $pin = bin2hex(random_bytes(12));
        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.($event->context['exception'] ?? '');
        });
        RateLimiter::shouldReceive('hit')->once()->andThrow(new RuntimeException('Cache unavailable.'));

        $response = $this->post(route('login.cashier'), [
            'store_code' => 'CF-CASH01',
            'staff' => 'CSR-001',
            'pin' => $pin,
        ])->assertServerError();

        $this->assertFalse(str_contains($response->getContent(), $pin));
        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString($pin, implode("\n", $logged));
    }

    public function test_cashier_login_regenerates_the_session_and_logout_invalidates_it(): void
    {
        $cashier = $this->createCashier();
        $this->withSession(['logout_probe' => true]);
        $initialId = session()->getId();
        $initialToken = session()->token();
        $cookie = config('session.cookie');

        $this->withCookie($cookie, $initialId)->post(route('login.cashier'), [
            'store_code' => $cashier->store_code,
            'staff' => $cashier->staff_code,
            'pin' => '738291',
        ])->assertRedirect(route('pos'));

        $this->assertAuthenticatedAs($cashier);
        $authenticatedId = session()->getId();
        $authenticatedToken = session()->token();
        $this->assertNotSame($initialId, $authenticatedId);
        $this->assertNotSame($initialToken, $authenticatedToken);

        $this->withCookie($cookie, $authenticatedId)->post(route('logout'))
            ->assertRedirect('/')
            ->assertSessionMissing('logout_probe');

        $this->assertGuest();
        $this->assertNotSame($authenticatedId, session()->getId());
        $this->assertNotSame($authenticatedToken, session()->token());
        $this->assertSame('', session()->getHandler()->read($authenticatedId));
    }

    public function test_cashier_cannot_login_using_another_cafes_store_code(): void
    {
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-LOGIN01',
        ]);
        $otherCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-LOGIN02',
        ]);
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-LOGIN',
            'cafe_id' => $otherCafe->id,
            'store_code' => $cafe->store_code,
            'cashier_pin' => Hash::make('123456'),
            'pos_permissions' => ['transactions'],
        ]);

        $this->post(route('login.cashier'), [
            'store_code' => $cafe->store_code,
            'staff' => $cashier->staff_code,
            'pin' => '123456',
        ])->assertSessionHasErrors(['pin' => 'Kode gerai, kode staf, atau PIN tidak valid.']);

        $this->assertGuest();

        $this->post(route('login.cashier'), [
            'store_code' => $otherCafe->store_code,
            'staff' => $cashier->staff_code,
            'pin' => '123456',
        ])->assertRedirect(route('pos'));
        $this->assertAuthenticatedAs($cashier);
    }

    public function test_owner_can_register_a_cashier_who_can_then_access_pos(): void
    {
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-OWNER01',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $cafe->store_code,
        ]);
        $cafe->owner()->associate($owner)->save();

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
        $this->assertFalse($cashier->hasVerifiedEmail());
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
        Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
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
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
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
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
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
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-OWNER02',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $cafe->store_code,
        ]);
        $cafe->owner()->associate($owner)->save();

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
        $assignedCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-OWNER03',
        ]);
        $otherCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-OWNER04',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $assignedCafe->store_code,
        ]);
        $assignedCafe->owner()->associate($owner)->save();

        $this->actingAs($owner)
            ->post(route('owner.cashiers.store'), [
                'name' => 'Assigned Cafe Cashier',
                'email' => 'assigned-cafe-cashier@example.com',
                'pin' => '123456',
                'store_code' => $otherCafe->store_code,
                'cafe_id' => $otherCafe->id,
                'owner_id' => $owner->id,
                'role' => 'admin',
                'pos_permissions' => ['void'],
            ])
            ->assertRedirect();

        $cashier = User::query()
            ->where('email', 'assigned-cafe-cashier@example.com')
            ->firstOrFail();

        $this->assertSame('cashier', $cashier->role);
        $this->assertSame($assignedCafe->store_code, $cashier->store_code);
        $this->assertSame($assignedCafe->id, $cashier->cafe_id);
        $this->assertSame([], $cashier->pos_permissions);
    }

    public function test_owner_cashier_list_contains_only_its_assigned_cafe(): void
    {
        $assignedCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-OWNER05',
        ]);
        $otherCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-OWNER06',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $assignedCafe->store_code,
        ]);
        $assignedCafe->owner()->associate($owner)->save();
        User::factory()->create([
            'role' => 'cashier',
            'name' => 'Assigned Cafe Cashier',
            'staff_code' => 'CSR-101',
            'cafe_id' => $assignedCafe->id,
            'store_code' => $assignedCafe->store_code,
        ]);
        User::factory()->create([
            'role' => 'cashier',
            'name' => 'Other Cafe Cashier',
            'staff_code' => 'CSR-102',
            'cafe_id' => $otherCafe->id,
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
        $assignedCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-OWNER07',
        ]);
        $otherCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-OWNER08',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $assignedCafe->store_code,
        ]);
        $assignedCafe->owner()->associate($owner)->save();
        $otherCashier = User::factory()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-108',
            'cafe_id' => $otherCafe->id,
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
        $assignedCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-OWNER09',
        ]);
        $otherCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-OWNER10',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $assignedCafe->store_code,
        ]);
        $assignedCafe->owner()->associate($owner)->save();
        $otherCashier = User::factory()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-110',
            'cafe_id' => $otherCafe->id,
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

    public function test_owner_can_deactivate_cashier_from_its_assigned_cafe(): void
    {
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-OWNER11',
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => $cafe->store_code,
        ]);
        $cafe->owner()->associate($owner)->save();
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-111',
            'cafe_id' => $cafe->id,
            'store_code' => $cafe->store_code,
        ]);

        $this->actingAs($owner)
            ->delete(route('owner.cashiers.destroy', $cashier->staff_code))
            ->assertRedirect();

        $this->assertNotNull(User::findOrFail($cashier->id)->deactivated_at);
    }

    #[DataProvider('invalidPosAssignments')]
    public function test_pos_rejects_owner_or_cashier_without_a_matching_cafe(string $role, ?string $storeCode): void
    {
        Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'ART-88',
            'name' => 'Default Tenant Cafe',
        ]);
        $user = User::factory()->create([
            'role' => $role,
            'store_code' => $storeCode,
            'cashier_pin' => $role === 'cashier' ? Hash::make('738291') : null,
        ]);

        $this->actingAsWithCashierSession($user)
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
        $assignedCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-POS001',
            'name' => 'Assigned Cafe',
        ]);
        $otherCafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-POS002',
            'name' => 'Other Cafe',
        ]);
        $this->createMenuItem($assignedCafe, 'Assigned Cafe Menu');
        $this->createMenuItem($otherCafe, 'Other Cafe Menu');
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'cafe_id' => $assignedCafe->id,
            'store_code' => $assignedCafe->store_code,
            'cashier_pin' => Hash::make('738291'),
            'pos_permissions' => ['transactions'],
        ]);

        $this->actingAsWithCashierSession($cashier)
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
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create([
            'store_code' => 'CF-CASH01',
        ]);

        return User::factory()->unverified()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-001',
            'cafe_id' => $cafe->id,
            'store_code' => $cafe->store_code,
            'cashier_pin' => Hash::make('738291'),
            'shift' => 'Pagi (07.00 – 15.00)',
            'pos_permissions' => ['transactions'],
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

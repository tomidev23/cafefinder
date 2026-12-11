<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CashierPinResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_owner_can_reset_pin_for_a_cashier_at_their_cafe(): void
    {
        [$owner, $cashier] = $this->createOwnerAndCashier();
        $dashboard = route('dashboard.role', ['role' => 'owner', 'view' => 'cashierStaff']);

        $this->actingAs($owner)->from($dashboard)
            ->patch(route('owner.cashiers.pin', $cashier->staff_code), ['pin' => '012345'])
            ->assertRedirect($dashboard)
            ->assertSessionHas('status', 'PIN kasir berhasil diperbarui.')
            ->assertSessionMissingInput('pin')
            ->assertDontSee('012345');

        $newHash = $cashier->fresh()->cashier_pin;
        $this->assertNotSame($cashier->cashier_pin, $newHash);
        $this->assertNotSame('012345', $newHash);
        $this->assertTrue(Hash::check('012345', $newHash));

        $this->post(route('logout'));
        $this->post(route('login.cashier'), [
            'store_code' => $cashier->store_code,
            'staff' => $cashier->staff_code,
            'pin' => '738291',
        ])->assertSessionHasErrors('pin');
        $this->assertGuest();

        $this->post(route('login.cashier'), [
            'store_code' => $cashier->store_code,
            'staff' => $cashier->staff_code,
            'pin' => '012345',
        ])->assertRedirect(route('pos'));
        $this->assertAuthenticatedAs($cashier);
    }

    public function test_owner_cannot_reset_a_cashier_pin_at_another_cafe(): void
    {
        [, $cashier] = $this->createOwnerAndCashier();
        $otherOwner = User::factory()->create(['role' => 'owner']);
        Cafe::factory()->for($otherOwner, 'owner')->create(['store_code' => 'CF-OTHER']);

        $this->actingAs($otherOwner)
            ->patch(route('owner.cashiers.pin', $cashier->staff_code), ['pin' => '012345'])
            ->assertNotFound();

        $this->assertSame($cashier->cashier_pin, $cashier->fresh()->cashier_pin);
    }

    #[TestWith(['array'])]
    #[TestWith(['database'])]
    public function test_pin_reset_revokes_only_the_target_cashiers_existing_sessions(string $driver): void
    {
        config(['session.driver' => $driver]);
        [$owner, $cashier] = $this->createOwnerAndCashier();
        $otherCashier = User::factory()->for($cashier->cafe, 'cafe')->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-OTHER',
            'pos_permissions' => ['transactions'],
            'cashier_pin' => Hash::make('738291'),
        ]);
        $firstSession = $this->startCashierSession($cashier);
        $secondSession = $this->startCashierSession($cashier);
        $otherSession = $this->startCashierSession($otherCashier);
        $this->withSessionCookie()->post(route('login'), [
            'email' => $owner->email,
            'password' => 'password',
        ])->assertRedirect();
        $ownerSession = session()->getId();

        $this->withSessionCookie($ownerSession)
            ->patch(route('owner.cashiers.pin', $cashier->staff_code), ['pin' => '012345'])
            ->assertSessionHas('status', 'PIN kasir berhasil diperbarui.');

        $this->withSessionCookie($firstSession)->get(route('pos'))
            ->assertRedirect(route('login', ['role' => 'cashier']));
        $this->assertGuest();
        $this->assertSame('', session()->getHandler()->read($firstSession));

        $this->withSessionCookie($secondSession)->withCredentials()
            ->getJson(route('profile.edit'))->assertUnauthorized();
        $this->assertGuest();
        $this->assertSame('', session()->getHandler()->read($secondSession));

        $this->withSessionCookie($otherSession)->get(route('pos'))->assertOk();
        $this->assertAuthenticatedAs($otherCashier);

        $this->withSessionCookie($ownerSession)->get(route('profile.edit'))->assertOk();
        $this->assertAuthenticatedAs($owner);

        $this->startCashierSession($cashier, '012345');
        $this->assertAuthenticatedAs($cashier);
    }

    #[TestWith(['visitor'])]
    #[TestWith(['cashier'])]
    #[TestWith(['admin'])]
    public function test_non_owners_cannot_reset_a_cashier_pin(string $role): void
    {
        [, $cashier] = $this->createOwnerAndCashier();
        $user = User::factory()->create([
            'role' => $role,
            'cashier_pin' => $role === 'cashier' ? Hash::make('738291') : null,
        ]);

        ($role === 'admin' ? $this->actingAsAdmin($user) : $this->actingAsWithCashierSession($user))
            ->patch(route('owner.cashiers.pin', $cashier->staff_code), ['pin' => '012345'])
            ->assertForbidden();

        $this->assertSame($cashier->cashier_pin, $cashier->fresh()->cashier_pin);
    }

    public function test_owner_must_verify_their_email_to_reset_a_cashier_pin(): void
    {
        [$owner, $cashier] = $this->createOwnerAndCashier();
        $owner->forceFill(['email_verified_at' => null])->save();

        $this->actingAs($owner)
            ->patch(route('owner.cashiers.pin', $cashier->staff_code), ['pin' => '012345'])
            ->assertRedirect(route('verification.notice'));

        $this->assertSame($cashier->cashier_pin, $cashier->fresh()->cashier_pin);
    }

    public function test_validation_does_not_flash_pin_on_provisioning_or_reset(): void
    {
        [$owner, $cashier] = $this->createOwnerAndCashier();
        $this->actingAs($owner)
            ->post(route('owner.cashiers.store'), ['pin' => '012345'])
            ->assertSessionHasErrors(['name', 'email'])
            ->assertSessionMissingInput('pin');

        $this->patch(route('owner.cashiers.pin', $cashier->staff_code), ['pin' => '0123456'])
            ->assertSessionHasErrors('pin')
            ->assertSessionMissingInput('pin');

        $this->assertSame($cashier->cashier_pin, $cashier->fresh()->cashier_pin);
    }

    /** @return array{User, User} */
    private function createOwnerAndCashier(): array
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['store_code' => 'CF-RESET']);
        $cashier = User::factory()->for($cafe, 'cafe')->unverified()->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-RESET',
            'store_code' => $cafe->store_code,
            'cashier_pin' => Hash::make('738291'),
            'pos_permissions' => ['transactions'],
        ]);

        return [$owner, $cashier];
    }

    private function startCashierSession(User $cashier, string $pin = '738291'): string
    {
        $this->withSessionCookie()
            ->post(route('login.cashier'), [
                'store_code' => $cashier->cafe->store_code,
                'staff' => $cashier->staff_code,
                'pin' => $pin,
            ])->assertRedirect(route('pos'));

        return session()->getId();
    }

    private function withSessionCookie(?string $id = null): static
    {
        session()->flush();
        Auth::forgetGuards();

        return $this->withCookie(config('session.cookie'), $id ?? Str::random(40));
    }
}

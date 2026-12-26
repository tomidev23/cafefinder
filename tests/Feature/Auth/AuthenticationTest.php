<?php

namespace Tests\Feature\Auth;

use App\Models\Cafe;
use App\Models\User;
use App\Services\AdminTwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard.role', ['role' => 'visitor'], absolute: false));
    }

    public function test_invalid_public_credentials_use_a_generic_indonesian_message(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'incorrect-password',
        ])->assertSessionHasErrors([
            'email' => 'Email atau kata sandi tidak valid.',
        ]);

        $this->assertGuest();
    }

    public function test_owner_can_authenticate_without_a_submitted_role(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        $this->post('/login', [
            'email' => $owner->email,
            'password' => 'password',
        ])->assertRedirect(route('profile.edit', absolute: false));

        $this->assertAuthenticatedAs($owner);
    }

    public function test_unsupported_role_cannot_authenticate_through_public_login(): void
    {
        $unsupported = User::factory()->create(['role' => 'unsupported']);

        $this->post('/login', [
            'email' => $unsupported->email,
            'password' => 'password',
        ])->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
    }

    public function test_cashier_cannot_authenticate_with_email_and_password(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);

        $this->post('/login', [
            'email' => $cashier->email,
            'password' => 'password',
        ])->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
    }

    public function test_administrator_cannot_start_an_admin_session_from_public_login(): void
    {
        $administrator = User::factory()->create([
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        $response = $this->post('/login', [
            'email' => $administrator->email,
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors(['email' => __('auth.failed')]);
        $this->assertGuest();
        $response->assertSessionMissing(AdminTwoFactor::PENDING_KEY);
    }

    public function test_public_login_role_parameter_cannot_expand_account_allowlist(): void
    {
        $administrator = User::factory()->create(['role' => 'admin']);

        $response = $this->post('/login', [
            'email' => $administrator->email,
            'password' => 'password',
            'role' => 'admin',
        ]);

        $response->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
        $response->assertSessionMissing(AdminTwoFactor::PENDING_KEY);
    }

    public function test_dedicated_cashier_login_page_is_available(): void
    {
        $this->withoutVite()->get('/login/cashier')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Auth/CashierLogin'));
    }

    public function test_legacy_cashier_login_entry_redirects_to_dedicated_page(): void
    {
        $this->get('/login?role=cashier')
            ->assertRedirect(route('login.cashier.create', absolute: false));
    }

    public function test_cashier_validation_returns_to_dedicated_login_page(): void
    {
        $this->from(route('login.cashier.create', absolute: false))
            ->post(route('login.cashier'), [])
            ->assertRedirect(route('login.cashier.create', absolute: false))
            ->assertSessionHasErrors(['store_code', 'staff', 'pin']);
    }

    #[DataProvider('loginRoles')]
    public function test_login_role_input_does_not_change_the_users_role(
        string $existingRole,
        string $requestedRole,
    ): void {
        $user = User::factory()->create([
            'email' => "login-role-{$existingRole}-{$requestedRole}@example.com",
            'role' => $existingRole,
        ]);

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'role' => $requestedRole,
        ]);

        $this->assertGuest();
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'role' => $existingRole,
        ]);
        $response->assertSessionHasErrors('email');
    }

    public function test_visitor_and_owner_can_login_when_portal_role_matches(): void
    {
        $visitor = User::factory()->create([
            'role' => 'visitor',
        ]);

        $this->post('/login', [
            'email' => $visitor->email,
            'password' => 'password',
            'role' => 'visitor',
        ])
            ->assertRedirect(route('dashboard.role', ['role' => 'visitor'], absolute: false));

        $this->assertAuthenticatedAs($visitor);
        $this->post('/logout');

        $owner = User::factory()->create([
            'role' => 'owner',
        ]);

        Cafe::factory()->create([
            'owner_id' => $owner->id,
            'store_code' => 'CF-AUTH1',
        ]);

        $this->post('/login', [
            'email' => $owner->email,
            'password' => 'password',
            'role' => 'owner',
        ])
            ->assertRedirect(route('dashboard.role', ['role' => 'owner'], absolute: false));

        $this->assertAuthenticatedAs($owner);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function loginRoles(): array
    {
        return [
            'visitor cannot select owner' => ['visitor', 'owner'],
            'visitor cannot select admin' => ['visitor', 'admin'],
            'visitor cannot select cashier' => ['visitor', 'cashier'],
            'owner cannot select visitor' => ['owner', 'visitor'],
            'admin cannot select visitor' => ['admin', 'visitor'],
            'cashier cannot select owner' => ['cashier', 'owner'],
        ];
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_active_admin_can_access_admin_and_legacy_route_redirects_there(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAsAdmin($admin)->get(route('admin.index'))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Overview'));
        $this->get('/dashboard/admin')->assertRedirect(route('admin.index'));
    }

    public function test_unverified_or_deactivated_admin_cannot_access_admin(): void
    {
        $unverified = User::factory()->unverified()->create(['role' => 'admin']);
        $this->actingAs($unverified)->get(route('admin.index'))->assertRedirect(route('verification.notice'));

        $inactive = User::factory()->create(['role' => 'admin', 'deactivated_at' => now()]);
        $this->actingAs($inactive)->get(route('admin.index'))->assertRedirect(route('login'));
    }

    public function test_guest_and_every_non_admin_role_are_denied_admin_access(): void
    {
        $this->get(route('admin.index'))->assertRedirect(route('admin.login'));

        foreach (['visitor', 'owner', 'cashier'] as $role) {
            $user = User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
            $response = $this->actingAs($user)->get(route('admin.index'));
            $this->assertFalse($response->isSuccessful(), "{$role} must not access admin routes.");
        }
    }

    public function test_admin_cannot_access_pos_or_delete_account_through_profile(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($admin)->get(route('pos'))->assertForbidden();
        $this->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertSessionHasErrors('password');
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'deactivated_at' => null]);
    }

    public function test_admin_login_redirects_to_admin_and_public_registration_cannot_create_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->post(route('login'), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('admin.two-factor.setup'));
        $this->post(route('logout'));

        Notification::fake();
        $this->post(route('register'), [
            'name' => 'Public Admin Attempt', 'email' => 'public-admin@example.test',
            'password' => 'password', 'password_confirmation' => 'password', 'role' => 'admin',
        ])->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', ['email' => 'public-admin@example.test']);
    }

    public function test_cli_provisioning_creates_new_unverified_admin_with_hidden_password_prompts(): void
    {
        Notification::fake();

        $this->artisan('cafefinder:provision-admin')
            ->expectsQuestion('Administrator name', 'Platform Admin')
            ->expectsQuestion('Administrator email', 'platform-admin@example.test')
            ->expectsQuestion('Password (hidden)', 'Secure-Admin-Password-2026!')
            ->expectsQuestion('Confirm password (hidden)', 'Secure-Admin-Password-2026!')
            ->expectsOutput('Administrator created. Verify the email address before signing in.')
            ->assertSuccessful();

        $admin = User::query()->where('email', 'platform-admin@example.test')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertNull($admin->email_verified_at);
        Notification::assertSentTo($admin, VerifyEmail::class);
    }
}

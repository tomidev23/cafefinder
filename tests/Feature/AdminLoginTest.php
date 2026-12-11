<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_sent_to_the_admin_login_page_and_can_render_it(): void
    {
        $this->get('/admin')->assertRedirect(route('admin.login'));

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Login'));
    }

    public function test_admin_password_login_requires_two_factor_enrollment_before_dashboard_access(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->get(route('admin.login'))->assertOk();
        $sessionId = $this->app['session']->driver()->getId();

        $this->post(route('admin.login.store'), [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('admin.two-factor.setup'));

        $this->assertAuthenticatedAs($admin);
        $this->assertNotSame($sessionId, $this->app['session']->driver()->getId());
        $this->get(route('admin.index'))->assertRedirect(route('admin.two-factor.setup'));

        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    public function test_owner_cashier_and_visitor_cannot_login_through_admin_portal(): void
    {
        foreach (['owner', 'cashier', 'visitor'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->post(route('admin.login.store'), [
                'email' => $user->email,
                'password' => 'password',
            ])->assertSessionHasErrors('email');

            $this->assertGuest();
        }
    }

    public function test_inactive_admin_cannot_login_and_unverified_admin_is_sent_to_verification(): void
    {
        $inactive = User::factory()->create(['role' => 'admin', 'deactivated_at' => now()]);

        $this->post(route('admin.login.store'), [
            'email' => $inactive->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();

        $unverified = User::factory()->unverified()->create(['role' => 'admin']);

        $this->post(route('admin.login.store'), [
            'email' => $unverified->email,
            'password' => 'password',
        ])->assertRedirect(route('verification.notice'));

        $this->assertAuthenticatedAs($unverified);
        $this->get('/admin')->assertRedirect(route('verification.notice'));
    }

    public function test_other_authenticated_roles_cannot_use_admin_logout(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        $this->actingAs($owner)->post(route('admin.logout'))->assertForbidden();
        $this->assertAuthenticatedAs($owner);
    }
}

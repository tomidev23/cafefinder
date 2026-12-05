<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => 'visitor',
            'cafe_name' => '',
            'cafe_area' => '',
            'cafe_address' => '',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard.role', ['role' => 'visitor'], absolute: false));
    }

    public function test_new_owner_can_register_with_cafe_details(): void
    {
        $response = $this->post('/register', [
            'name' => 'Owner Test',
            'email' => 'owner@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => 'owner',
            'cafe_name' => 'Kopi Baru',
            'cafe_area' => 'Batam Center',
            'cafe_address' => 'Jl. Engku Putri No. 10',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard.role', ['role' => 'owner'], absolute: false));
    }

    #[DataProvider('nonPublicRoles')]
    public function test_public_registration_rejects_privileged_roles(string $role): void
    {
        $response = $this->from('/register')->post('/register', [
            'name' => 'Admin Attempt',
            'email' => "{$role}-attempt@example.com",
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => $role,
        ]);

        $this->assertGuest();
        $response->assertRedirect('/register');
        $response->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', [
            'email' => "{$role}-attempt@example.com",
        ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonPublicRoles(): array
    {
        return [
            'admin' => ['admin'],
            'cashier' => ['cashier'],
        ];
    }

    public function test_visitor_registration_ignores_mismatched_role_intended_url(): void
    {
        $response = $this->withSession(['url.intended' => '/dashboard/owner'])
            ->post('/register', [
                'name' => 'Visitor User',
                'email' => 'visitor-intended@example.com',
                'password' => 'password',
                'password_confirmation' => 'password',
                'role' => 'visitor',
                'cafe_name' => '',
                'cafe_area' => '',
                'cafe_address' => '',
            ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard.role', ['role' => 'visitor'], absolute: false));
    }
}

<?php

namespace Tests\Feature\Auth;

use App\Models\User;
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

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'role' => $existingRole,
        ]);
        $response->assertRedirect(route('dashboard.role', ['role' => $existingRole], absolute: false));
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

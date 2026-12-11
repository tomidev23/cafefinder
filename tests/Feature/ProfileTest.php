<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get('/profile');

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
        $this->get(route('dashboard.role', ['role' => 'visitor', 'tab' => 'orders']))
            ->assertRedirect(route('verification.notice'));
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_profile_update_does_not_allow_role_tenant_or_pos_permission_changes(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patch(route('profile.update'), [
            'name' => 'Updated Name',
            'email' => $user->email,
            'role' => 'admin',
            'cafe_id' => 123,
            'owner_id' => 123,
            'pos_permissions' => ['transactions', 'void'],
        ])->assertRedirect(route('profile.edit'));

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Updated Name',
            'role' => 'visitor',
            'cafe_id' => null,
            'pos_permissions' => null,
        ]);
    }

    public function test_visitor_can_anonymize_their_account_and_lose_access(): void
    {
        $user = User::factory()->create();
        $originalEmail = $user->email;

        $response = $this
            ->actingAs($user)
            ->delete('/profile', [
                'password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertGuest();
        $this->assertNotNull($user->fresh()->deactivated_at);
        $this->assertSame('Pengunjung Anonim', $user->fresh()->name);
        $this->assertNotSame($originalEmail, $user->fresh()->email);
        $this->post(route('login'), ['email' => $originalEmail, 'password' => 'password'])
            ->assertSessionHasErrors('email');
    }

    public function test_correct_password_must_be_provided_to_delete_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->delete('/profile', [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrors('password')
            ->assertRedirect('/profile');

        $this->assertNotNull($user->fresh());
    }

    public function test_owner_account_deactivation_is_blocked_by_a_pending_visitor_order(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        DB::table('orders')->insert([
            'cafe_id' => $cafe->id,
            'order_code' => 'OWNER-PENDING-PROFILE',
            'order_type' => 'take-away',
            'status' => 'pending',
            'subtotal' => '10.00',
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'total_amount' => '10.00',
            'ordered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)->from('/profile')->delete('/profile', ['password' => 'password'])
            ->assertSessionHasErrors('password');

        $this->assertNull($owner->fresh()->deactivated_at);
    }
}

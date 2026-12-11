<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_link_screen_can_be_rendered(): void
    {
        $response = $this->get('/forgot-password');

        $response->assertStatus(200);
    }

    public function test_reset_password_link_can_be_requested(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_public_password_reset_link_is_not_issued_for_cashiers(): void
    {
        Notification::fake();
        $cashier = User::factory()->create(['role' => 'cashier']);

        $this->post('/forgot-password', ['email' => $cashier->email])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Jika alamat email memenuhi syarat, tautan reset kata sandi akan dikirim.');

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $cashier->email]);
    }

    public function test_cashier_cannot_use_a_previously_issued_password_reset_token(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $token = Password::createToken($cashier);
        $originalPassword = $cashier->password;

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $cashier->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasErrors(['email' => __(Password::INVALID_TOKEN)]);

        $this->assertSame($originalPassword, $cashier->fresh()->password);
        $this->assertGuest();
    }

    public function test_reset_password_screen_can_be_rendered(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
            $response = $this->get('/reset-password/'.$notification->token);

            $response->assertStatus(200);

            return true;
        });
    }

    public function test_reset_link_request_returns_the_same_response_for_known_unknown_and_throttled_emails(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        foreach ([$user->email, 'unknown@example.com', $user->email] as $email) {
            $this->post(route('password.email'), ['email' => $email])
                ->assertRedirect(route('password.request'))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('status', 'Jika alamat email memenuhi syarat, tautan reset kata sandi akan dikirim.');
        }

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
        $this->assertDatabaseCount('password_reset_tokens', 1);
    }

    public function test_reset_submission_uses_the_same_error_for_an_unknown_account_and_an_invalid_token(): void
    {
        $user = User::factory()->create();

        foreach ([$user->email, 'unknown@example.com'] as $email) {
            $this->post(route('password.store'), [
                'token' => 'invalid-token',
                'email' => $email,
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])->assertSessionHasErrors(['email' => __(Password::INVALID_TOKEN)]);
        }
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $response = $this->post('/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login'));

            return true;
        });
    }
}

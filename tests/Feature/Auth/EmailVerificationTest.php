<?php

namespace Tests\Feature\Auth;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_verification_screen_can_be_rendered(): void
    {
        $user = User::factory()->unverified()->create();

        $response = $this->actingAs($user)->get('/verify-email');

        $response->assertStatus(200);
    }

    public function test_email_can_be_verified(): void
    {
        $user = User::factory()->unverified()->create();

        Event::fake();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $response = $this->actingAs($user)->get($verificationUrl);

        Event::assertDispatched(Verified::class);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $response->assertRedirect(route('dashboard', absolute: false).'?verified=1');
    }

    public function test_email_is_not_verified_with_invalid_hash(): void
    {
        $user = User::factory()->unverified()->create();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1('wrong-email')]
        );

        $this->actingAs($user)->get($verificationUrl);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_expired_verification_link_does_not_verify_the_user(): void
    {
        $user = User::factory()->unverified()->create();
        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->subMinute(),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $this->actingAs($user)->get($verificationUrl)->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_owner_requires_verification_to_access_operational_routes(): void
    {
        $owner = User::factory()->unverified()->create(['role' => 'owner']);
        Cafe::factory()->for($owner, 'owner')->create(['store_code' => 'CF-VERIFY']);
        $dashboardUrl = route('dashboard.role', ['role' => 'owner']);

        $this->actingAs($owner)->get($dashboardUrl)
            ->assertRedirect(route('verification.notice'));
        $this->get(route('pos'))->assertRedirect(route('verification.notice'));
        $this->patchJson(route('owner.cafe.update'))->assertForbidden();
        $this->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('mustVerifyEmail', true));

        $this->get($dashboardUrl)->assertRedirect(route('verification.notice'));
        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addHour(),
            ['id' => $owner->id, 'hash' => sha1($owner->email)]
        );
        $this->get($verificationUrl)->assertRedirect($dashboardUrl);
        $this->get($dashboardUrl)->assertOk();
    }

    public function test_owner_without_a_cafe_returns_to_profile_after_verification(): void
    {
        $owner = User::factory()->unverified()->create(['role' => 'owner']);
        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addHour(),
            ['id' => $owner->id, 'hash' => sha1($owner->email)]
        );

        $this->actingAs($owner)
            ->withSession(['url.intended' => route('dashboard.role', ['role' => 'owner'])])
            ->get($verificationUrl)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionMissing('url.intended');

        $this->assertTrue($owner->fresh()->hasVerifiedEmail());
        $this->get(route('profile.edit'))->assertOk();
    }

    public function test_unverified_visitor_can_browse_and_save_favorites_but_cannot_open_orders(): void
    {
        $visitor = User::factory()->unverified()->create();
        $cafe = Cafe::factory()->create(['store_code' => 'CF-VISIT']);

        $this->actingAs($visitor)->get('/')->assertOk();
        $this->from('/')->post(route('visitor.favorites.toggle', $cafe))->assertRedirect('/');
        $this->assertDatabaseHas('favorites', ['user_id' => $visitor->id, 'cafe_id' => $cafe->id]);
        $this->get(route('dashboard.role', ['role' => 'visitor', 'tab' => 'orders']))
            ->assertRedirect(route('verification.notice'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AuthRedirectSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_authentication_and_verification_endpoints_are_registered_once(): void
    {
        foreach ([
            ['verify-email', 'GET'],
            ['verify-email/{id}/{hash}', 'GET'],
            ['email/verification-notification', 'POST'],
            ['confirm-password', 'GET'],
            ['confirm-password', 'POST'],
            ['password', 'PUT'],
            ['logout', 'POST'],
        ] as [$uri, $method]) {
            $matches = collect(Route::getRoutes())->filter(fn ($route): bool => $route->uri() === $uri
                && in_array($method, $route->methods(), true));

            $this->assertCount(1, $matches, "Expected one {$method} route for {$uri}.");
        }
    }

    #[TestWith(['/dashboard/visitor?tab=orders&cafe=kopi%20batam'])]
    public function test_login_keeps_an_internal_deep_link_as_a_relative_location(string $target): void
    {
        $visitor = User::factory()->create();
        $response = $this->withSession(['url.intended' => $target])->post(route('login'), [
            'email' => $visitor->email,
            'password' => 'password',
        ])->assertSessionMissing('url.intended');

        $this->assertSame('/dashboard/visitor?tab=orders&cafe=kopi%20batam', $response->headers->get('Location'));
        $this->assertAuthenticatedAs($visitor);
    }

    public function test_login_accepts_an_absolute_intended_url_on_the_current_origin(): void
    {
        $visitor = User::factory()->create();
        $target = request()->getSchemeAndHttpHost().'/dashboard/visitor?tab=orders&cafe=kopi%20batam';

        $response = $this->withSession(['url.intended' => $target])->post(route('login'), [
            'email' => $visitor->email,
            'password' => 'password',
        ]);

        $this->assertSame('/dashboard/visitor?tab=orders&cafe=kopi%20batam', $response->headers->get('Location'));
        $this->assertAuthenticatedAs($visitor);
    }

    #[TestWith(['https://outside.example/dashboard/visitor'])]
    #[TestWith(['//outside.example/dashboard/visitor'])]
    #[TestWith(['http://localhost:8080/dashboard/visitor'])]
    #[TestWith(['http://staff@localhost/dashboard/visitor'])]
    #[TestWith(['/dashboard/visitor-lookalike'])]
    #[TestWith(['/dashboard/%76isitor?tab=orders'])]
    #[TestWith(['/dashboard/visitor%2f..%2fowner'])]
    #[TestWith(['/dashboard/visitor/../owner'])]
    #[TestWith(['/dashboard/visitor\..\owner'])]
    #[TestWith(['/dashboard/owner'])]
    #[TestWith(['/pos'])]
    #[TestWith(['/verify-email'])]
    public function test_login_discards_disallowed_or_ambiguous_intended_urls(string $target): void
    {
        $visitor = User::factory()->create();
        $response = $this->withSession(['url.intended' => $target])->post(route('login'), [
            'email' => $visitor->email,
            'password' => 'password',
        ])->assertSessionMissing('url.intended');

        $this->assertSame('/dashboard/visitor', $response->headers->get('Location'));
        $this->get(route('dashboard.role', ['role' => 'owner']))->assertForbidden();
    }

    public function test_owner_without_a_cafe_keeps_the_provisioning_destination(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        $this->withSession(['url.intended' => '/pos'])->post(route('login'), [
            'email' => $owner->email,
            'password' => 'password',
        ])->assertRedirect(route('profile.edit'))
            ->assertSessionHas('status')
            ->assertSessionMissing('url.intended');
    }

    public function test_registration_does_not_redirect_to_an_external_host(): void
    {
        Notification::fake();

        $this->withSession(['url.intended' => 'https://outside.example/pricing'])
            ->post(route('register'), [
                'name' => 'New Visitor',
                'email' => 'new-visitor@example.com',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])->assertRedirect(route('dashboard.role', ['role' => 'visitor']))
            ->assertSessionMissing('url.intended');
    }

    public function test_login_validation_redirects_to_the_local_form_instead_of_an_external_referrer(): void
    {
        $this->from('https://outside.example/login?role=owner')
            ->post(route('login'), ['email' => 'invalid'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email', 'password']);

        $this->from(route('login', ['role' => 'owner']))
            ->post(route('login'), ['email' => 'invalid'])
            ->assertRedirect(route('login', ['role' => 'owner']));
    }

    #[TestWith([['transactions'], '/pos'])]
    #[TestWith([[], '/profile'])]
    public function test_cashier_uses_an_authorized_fallback_after_login(array $permissions, string $path): void
    {
        $cafe = Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create(['store_code' => 'CF-REDIRECT']);
        $cashier = User::factory()->for($cafe, 'cafe')->create([
            'role' => 'cashier',
            'staff_code' => 'CSR-REDIRECT',
            'cashier_pin' => Hash::make('012345'),
            'pos_permissions' => $permissions,
        ]);

        $this->withSession(['url.intended' => '//outside.example/pos'])
            ->post(route('login.cashier'), [
                'store_code' => $cafe->store_code,
                'staff' => $cashier->staff_code,
                'pin' => '012345',
            ])->assertRedirect($path)
            ->assertSessionMissing('url.intended');
        $this->assertAuthenticatedAs($cashier);
    }

    public function test_verification_preserves_the_pos_deep_link_for_an_owner_with_a_cafe(): void
    {
        $owner = User::factory()->unverified()->create(['role' => 'owner']);
        Cafe::factory()->for($owner, 'owner')->create(['store_code' => 'CF-OWNER']);

        $this->withSession(['url.intended' => route('pos')])->post(route('login'), [
            'email' => $owner->email,
            'password' => 'password',
        ])->assertRedirect(route('pos'));
        $this->get(route('pos'))->assertRedirect(route('verification.notice'));
        $this->get($this->verificationUrl($owner))->assertRedirect(route('pos'));
        $this->get(route('pos'))->assertOk();
    }

    public function test_verification_and_password_confirmation_discard_external_targets(): void
    {
        $visitor = User::factory()->unverified()->create();
        $this->actingAs($visitor)->withSession(['url.intended' => 'https://outside.example/profile'])
            ->get($this->verificationUrl($visitor))
            ->assertRedirect('/dashboard?verified=1')
            ->assertSessionMissing('url.intended');

        $this->withSession(['url.intended' => '//outside.example/'])
            ->post(route('password.confirm'), ['password' => 'password'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionMissing('url.intended');
    }

    public function test_resending_verification_uses_an_internal_destination(): void
    {
        Notification::fake();
        $visitor = User::factory()->unverified()->create();

        $this->actingAs($visitor)->from('https://outside.example/')
            ->post(route('verification.send'))
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', 'verification-link-sent');
    }

    private function verificationUrl(User $user): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addMinutes(5), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);
    }
}

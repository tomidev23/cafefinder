<?php

namespace Tests\Feature;

use App\Models\AdminTwoFactorCredential;
use App\Models\User;
use App\Services\AdminTwoFactor;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class AdminTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_mutating_two_factor_routes_use_the_named_rate_limiter(): void
    {
        $routes = app('router')->getRoutes();

        foreach ([
            'admin.two-factor.setup',
            'admin.two-factor.challenge',
            'admin.two-factor.security',
        ] as $routeName) {
            $this->assertNotContains('throttle:admin-two-factor', $routes->getByName($routeName)->gatherMiddleware());
        }

        foreach ([
            'admin.two-factor.setup.begin',
            'admin.two-factor.setup.confirm',
            'admin.two-factor.verify',
            'admin.two-factor.recovery-codes.regenerate',
        ] as $routeName) {
            $this->assertContains('throttle:admin-two-factor', $routes->getByName($routeName)->gatherMiddleware());
        }
    }

    public function test_enrollment_encrypts_secret_requires_password_and_totp_and_shows_recovery_codes_once(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->post(route('admin.login.store'), ['email' => $admin->email, 'password' => 'password', 'remember' => true])
            ->assertRedirect(route('admin.two-factor.setup'));
        $this->assertAuthenticatedAs($admin);
        $this->get(route('admin.index'))->assertRedirect(route('admin.two-factor.setup'));
        $this->get(route('admin.two-factor.setup'))->assertInertia(fn ($page) => $page
            ->component('Admin/TwoFactor/Setup')->where('setupStarted', false)->where('manualKey', null)->where('qrCode', null));

        $this->post(route('admin.two-factor.setup.begin'), ['current_password' => 'password'])
            ->assertRedirect(route('admin.two-factor.setup'))->assertSessionHasNoErrors()
            ->assertSessionHas(AdminTwoFactor::SETUP_STARTED_KEY, true);
        $this->get(route('admin.two-factor.setup'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn ($page) => $page->component('Admin/TwoFactor/Setup')
                ->where('setupStarted', true)->where('manualKey', fn ($value) => is_string($value) && strlen($value) >= 32)
                ->where('qrCode', fn ($value) => is_string($value) && str_starts_with($value, 'data:image/svg+xml;base64,')));

        $credential = AdminTwoFactorCredential::query()->where('user_id', $admin->id)->firstOrFail();
        $storedSecret = DB::table('admin_two_factor_credentials')->where('user_id', $admin->id)->value('secret');
        $this->assertNotSame($credential->secret, $storedSecret);
        $code = app('pragmarx.google2fa')->getCurrentOtp($credential->secret);

        $this->post(route('admin.two-factor.setup.confirm'), [
            'current_password' => 'password', 'authenticator_code' => $code,
        ])->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn ($page) => $page->component('Admin/TwoFactor/RecoveryCodes')->has('codes', 10));

        $credential->refresh();
        $this->assertNotNull($credential->confirmed_at);
        $this->assertCount(10, $credential->recovery_code_hashes['codes']);
        $this->assertNotContains($code, $credential->recovery_code_hashes['codes']);
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'admin.two_factor.enrolled')->count());
        $this->get(route('admin.index'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Overview')->missing('secret')->missing('recovery_code_hashes')->missing('password')->missing('cashier_pin'));
        $this->assertArrayNotHasKey('secret', $credential->toArray());
        $this->assertArrayNotHasKey('recovery_code_hashes', $credential->toArray());
    }

    public function test_public_login_rejects_admin_while_dedicated_login_requires_totp_and_replay_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $credential = $this->confirmedCredential($admin);
        $sessionId = $this->app['session']->driver()->getId();

        $this->post(route('login'), ['email' => $admin->email, 'password' => 'password', 'remember' => true])
            ->assertSessionHasErrors(['email' => __('auth.failed')]);
        $this->assertGuest();

        $this->post(route('admin.login.store'), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('admin.two-factor.challenge'));
        $this->assertNotSame($sessionId, $this->app['session']->driver()->getId());
        $this->get(route('admin.index'))->assertRedirect(route('admin.two-factor.challenge'));
        $code = app('pragmarx.google2fa')->getCurrentOtp($credential->secret);
        $this->post(route('admin.two-factor.verify'), ['authenticator_code' => $code])->assertRedirect(route('admin.index'));
        $this->get(route('admin.index'))->assertOk();

        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $this->post(route('admin.login.store'), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('admin.two-factor.challenge'));
        $this->post(route('admin.two-factor.verify'), ['authenticator_code' => $code])
            ->assertSessionHasErrors('authenticator_code');
        $this->assertArrayNotHasKey('authenticator_code', $this->app['session']->get('_old_input', []));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_recovery_code_is_hashed_single_use_and_regeneration_requires_both_factors(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $service = app(AdminTwoFactor::class);
        $recovery = $service->makeRecoveryCodes();
        $credential = $this->confirmedCredential($admin, $recovery['hashes']);
        $this->assertNotContains($recovery['plain'][0], $credential->recovery_code_hashes);

        $this->post(route('admin.login.store'), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('admin.two-factor.challenge'));
        $this->post(route('admin.two-factor.verify'), ['recovery_code' => $recovery['plain'][0]])
            ->assertRedirect(route('admin.index'));
        $this->assertCount(9, $credential->fresh()->recovery_code_hashes['codes']);

        $this->post(route('admin.logout'));
        $this->post(route('admin.login.store'), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('admin.two-factor.challenge'));
        $this->post(route('admin.two-factor.verify'), ['recovery_code' => $recovery['plain'][0]])
            ->assertSessionHasErrors('recovery_code');

        $this->actingAsAdmin($admin);
        $session = $this->app['session']->driver();
        $this->assertTrue((bool) $session->get(AdminTwoFactor::FULLY_AUTHENTICATED_KEY));
        $this->assertSame(
            app(AdminTwoFactor::class)->credentialFingerprint($admin->adminTwoFactorCredential()->firstOrFail()),
            $session->get(AdminTwoFactor::CREDENTIAL_FINGERPRINT_KEY),
        );
        $oldFingerprint = $session->get(AdminTwoFactor::CREDENTIAL_FINGERPRINT_KEY);
        $regenerated = $this->post(route('admin.two-factor.recovery-codes.regenerate'), [
            'current_password' => 'password', 'authenticator_code' => app('pragmarx.google2fa')->getCurrentOtp($credential->fresh()->secret),
        ]);
        $this->assertSame(200, $regenerated->status(), (string) $regenerated->headers->get('Location'));
        $regenerated->assertInertia(fn ($page) => $page->component('Admin/TwoFactor/RecoveryCodes')->has('codes', 10));
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'admin.two_factor.recovery_codes_regenerated')->count());
        $newCredential = AdminTwoFactorCredential::query()->where('user_id', $admin->id)->firstOrFail();
        $this->assertNotSame($oldFingerprint, app(AdminTwoFactor::class)->credentialFingerprint($newCredential));
        $this->withSession([
            AdminTwoFactor::FULLY_AUTHENTICATED_KEY => true,
            AdminTwoFactor::CREDENTIAL_FINGERPRINT_KEY => $oldFingerprint,
        ])->get(route('admin.index'))->assertRedirect(route('admin.login'));
    }

    public function test_pending_challenge_expires_and_cross_role_users_cannot_use_it(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->post(route('admin.login.store'), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('admin.two-factor.setup'));
        $this->travel(301)->seconds();
        $this->get(route('admin.two-factor.setup'))->assertRedirect(route('admin.login'));
        $this->assertGuest();

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->get(route('admin.two-factor.challenge'))->assertForbidden();
    }

    public function test_challenge_is_rate_limited_and_cannot_be_reached_without_password_stage(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $credential = $this->confirmedCredential($admin);
        $this->post(route('admin.login.store'), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('admin.two-factor.challenge'));

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('admin.two-factor.verify'), ['authenticator_code' => '000000'])->assertRedirect();
        }

        $this->post(route('admin.two-factor.verify'), ['authenticator_code' => '000000'])->assertTooManyRequests();
        $this->assertNull($credential->fresh()->last_used_counter);
    }

    public function test_admin_without_full_two_factor_session_and_legacy_remember_session_are_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.index'))->assertRedirect(route('admin.login'));
        $this->assertGuest();

        $credential = $this->confirmedCredential($admin);
        $this->assertNotSame('', $credential->getRawOriginal('secret'));
        $this->withSession([AdminTwoFactor::FULLY_AUTHENTICATED_KEY => true, AdminTwoFactor::CREDENTIAL_FINGERPRINT_KEY => 'stale'])
            ->actingAs($admin)->get(route('admin.index'))->assertRedirect(route('admin.login'));
    }

    public function test_recovery_cli_requires_confirmation_and_audits_verifiable_operator_without_fake_actor(): void
    {
        if (! function_exists('posix_geteuid')) {
            $this->markTestSkipped('CLI recovery requires POSIX process identity support.');
        }
        $admin = User::factory()->create(['role' => 'admin']);
        $credential = $this->confirmedCredential($admin);
        $this->actingAsAdmin($admin);

        $this->artisan('cafefinder:recover-admin-2fa '.$admin->email)
            ->expectsOutputToContain('Operator:')
            ->expectsConfirmation('Proceed with this recovery?', 'yes')
            ->expectsOutput('Authenticator reset. The administrator must sign in with password and enroll again.')
            ->assertSuccessful();

        $this->assertNull($credential->fresh()->secret);
        $this->assertNull($credential->fresh()->confirmed_at);
        $this->assertDatabaseHas('platform_audit_logs', ['actor_id' => null, 'action' => 'admin.two_factor.authenticator_reset']);
        $this->assertDatabaseHas('platform_audit_logs', ['actor_id' => null, 'action' => 'admin.two_factor.account_recovered']);
        $this->get(route('admin.index'))->assertRedirect(route('admin.login'));
    }

    public function test_audit_failure_rolls_back_enrollment_confirmation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->post(route('admin.login.store'), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('admin.two-factor.setup'));
        $this->post(route('admin.two-factor.setup.begin'), ['current_password' => 'password'])->assertRedirect();
        $credential = AdminTwoFactorCredential::query()->where('user_id', $admin->id)->firstOrFail();
        $code = app('pragmarx.google2fa')->getCurrentOtp($credential->secret);

        $twoFactor = Mockery::mock(AdminTwoFactor::class)->makePartial();
        $twoFactor->shouldReceive('audit')->andThrow(new \RuntimeException('Audit storage unavailable.'));
        $this->app->instance(AdminTwoFactor::class, $twoFactor);

        $this->post(route('admin.two-factor.setup.confirm'), [
            'current_password' => 'password', 'authenticator_code' => $code,
        ])->assertServerError();

        $this->assertNull($credential->fresh()->confirmed_at);
        $this->assertSame(0, DB::table('platform_audit_logs')->where('target_id', (string) $admin->id)
            ->where('action', 'admin.two_factor.enrolled')->count());
    }

    public function test_credential_foreign_key_restricts_deleting_an_administrator(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->confirmedCredential($admin);

        try {
            $admin->delete();
            $this->fail('A user with an authenticator credential must be protected by the RESTRICT foreign key.');
        } catch (QueryException) {
            $this->assertDatabaseHas('users', ['id' => $admin->id]);
        }
    }

    private function confirmedCredential(User $admin, array $recoveryHashes = []): AdminTwoFactorCredential
    {
        return AdminTwoFactorCredential::query()->create([
            'user_id' => $admin->id,
            'secret' => 'JBSWY3DPEHPK3PXP',
            'confirmed_at' => now()->subMinute(),
            'last_used_counter' => null,
            'recovery_code_hashes' => app(AdminTwoFactor::class)->recoveryCredentialData($recoveryHashes),
        ]);
    }
}

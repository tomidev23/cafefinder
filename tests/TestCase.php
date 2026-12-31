<?php

namespace Tests;

use App\Http\Middleware\EnsureCurrentCashierSession;
use App\Models\AdminTwoFactorCredential;
use App\Models\User;
use App\Services\AdminTwoFactor;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    protected function actingAsAdmin(User $user): static
    {
        $credential = AdminTwoFactorCredential::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'secret' => 'JBSWY3DPEHPK3PXP',
                'confirmed_at' => now(),
                'last_used_counter' => null,
                'recovery_code_hashes' => ['codes' => [], 'session_version' => (string) Str::uuid()],
            ],
        );
        $credential->refresh();

        return $this->actingAs($user)->withSession([
            AdminTwoFactor::PENDING_KEY => false,
            AdminTwoFactor::PENDING_EXPIRES_KEY => null,
            AdminTwoFactor::SETUP_STARTED_KEY => false,
            AdminTwoFactor::FULLY_AUTHENTICATED_KEY => true,
            AdminTwoFactor::CREDENTIAL_FINGERPRINT_KEY => app(AdminTwoFactor::class)->credentialFingerprint($credential),
        ]);
    }

    protected function actingAsWithCashierSession(User $user): static
    {
        return $this->actingAs($user)->withSession([
            EnsureCurrentCashierSession::SESSION_KEY => $user->cashierSessionFingerprint(),
        ]);
    }
}

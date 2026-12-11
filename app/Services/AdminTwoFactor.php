<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\AdminTwoFactorCredential;
use App\Models\PlatformAuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AdminTwoFactor
{
    public const PENDING_KEY = 'admin_2fa_pending';

    public const PENDING_EXPIRES_KEY = 'admin_2fa_pending_expires_at';

    public const FULLY_AUTHENTICATED_KEY = 'admin_2fa_authenticated';

    public const CREDENTIAL_FINGERPRINT_KEY = 'admin_2fa_credential_fingerprint';

    public const SETUP_STARTED_KEY = 'admin_2fa_setup_started';

    public const VALIDATED_USER_ATTRIBUTE = 'admin_2fa_validated_user_id';

    public const CHALLENGE_TTL_SECONDS = 300;

    /** @return array{plain: list<string>, hashes: list<string>} */
    public function makeRecoveryCodes(): array
    {
        $plain = [];
        $hashes = [];

        for ($index = 0; $index < 10; $index++) {
            $code = strtoupper(bin2hex(random_bytes(8)));
            $plain[] = implode('-', str_split($code, 4));
            $hashes[] = Hash::make($code);
        }

        return ['plain' => $plain, 'hashes' => $hashes];
    }

    public function beginPasswordStage(Request $request, User $user): string
    {
        Auth::guard('web')->logout();
        Auth::guard('web')->login($user, false);
        $request->session()->regenerate();
        $request->session()->put(self::PENDING_KEY, true);
        $request->session()->put(self::PENDING_EXPIRES_KEY, now()->addSeconds(self::CHALLENGE_TTL_SECONDS)->timestamp);
        $request->session()->forget([self::FULLY_AUTHENTICATED_KEY, self::CREDENTIAL_FINGERPRINT_KEY, self::SETUP_STARTED_KEY]);

        if (! $user->hasVerifiedEmail()) {
            return route('verification.notice');
        }

        $credential = $user->adminTwoFactorCredential()->first();

        return $credential?->confirmed_at !== null
            ? route('admin.two-factor.challenge')
            : route('admin.two-factor.setup');
    }

    public function isFullyAuthenticated(Request $request, User $user): bool
    {
        if ($user->role !== UserRole::ADMIN->value
            || ! $user->hasVerifiedEmail()
            || $user->deactivated_at !== null
            || ! (bool) $request->session()->get(self::FULLY_AUTHENTICATED_KEY, false)) {
            return false;
        }

        $credential = $user->adminTwoFactorCredential()->first();
        if (! $credential instanceof AdminTwoFactorCredential || $credential->confirmed_at === null || $credential->secret === null) {
            return false;
        }

        $fingerprint = $this->credentialFingerprint($credential);

        return hash_equals((string) $request->session()->get(self::CREDENTIAL_FINGERPRINT_KEY), $fingerprint);
    }

    public function markFullyAuthenticated(Request $request, User $user, AdminTwoFactorCredential $credential): void
    {
        $request->session()->forget([self::PENDING_KEY, self::PENDING_EXPIRES_KEY, self::SETUP_STARTED_KEY]);
        $request->session()->regenerate();
        $request->session()->put(self::FULLY_AUTHENTICATED_KEY, true);
        $request->session()->put(self::CREDENTIAL_FINGERPRINT_KEY, $this->credentialFingerprint($credential));
    }

    public function verifyCode(AdminTwoFactorCredential $credential, string $code): ?int
    {
        if ($credential->secret === null) {
            return null;
        }

        $lastCounter = $credential->last_used_counter;
        $counter = app('pragmarx.google2fa')->verifyKeyNewer(
            $credential->secret,
            preg_replace('/\s+/', '', $code),
            $lastCounter ?? -1,
            1,
        );

        return is_int($counter) && $counter >= 0 ? $counter : null;
    }

    public function consumeRecoveryCode(AdminTwoFactorCredential $credential, string $submittedCode): bool
    {
        $normalized = strtoupper(preg_replace('/[^A-F0-9]/i', '', $submittedCode));
        $recoveryData = $credential->recovery_code_hashes ?? [];
        $hashes = array_is_list($recoveryData) ? $recoveryData : ($recoveryData['codes'] ?? []);

        foreach ($hashes as $index => $hash) {
            if (is_string($hash) && Hash::check($normalized, $hash)) {
                unset($hashes[$index]);
                $recoveryData['codes'] = array_values($hashes);
                $credential->forceFill(['recovery_code_hashes' => $recoveryData])->save();

                return true;
            }
        }

        return false;
    }

    public function credentialFingerprint(AdminTwoFactorCredential $credential): string
    {
        $recoveryData = $credential->recovery_code_hashes ?? [];
        $sessionVersion = is_array($recoveryData) ? ($recoveryData['session_version'] ?? '') : '';

        return hash('sha256', (string) $credential->getRawOriginal('secret').'|'.(string) $credential->confirmed_at?->getTimestamp().'|'.(string) $sessionVersion);
    }

    /** @param list<string> $hashes
     * @return array{codes: list<string>, session_version: string}
     */
    public function recoveryCredentialData(array $hashes): array
    {
        return ['codes' => $hashes, 'session_version' => (string) Str::uuid()];
    }

    /** @param array<string, mixed> $metadata */
    public function audit(User $actor, string $action, array $metadata = []): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => $action,
            'target_type' => 'admin_two_factor_credential',
            'target_id' => (string) $actor->id,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }

    public function newSecret(): string
    {
        return app('pragmarx.google2fa')->generateSecretKey(32);
    }

    public function qrCode(User $user, string $secret): string
    {
        $qrCode = app('pragmarx.google2fa')->getQRCodeInline(config('app.name', 'CafeFinder'), $user->email, $secret, 240);

        return str_starts_with($qrCode, 'data:image/')
            ? $qrCode
            : 'data:image/svg+xml;base64,'.base64_encode($qrCode);
    }

    public function auditRecovery(User $user, string $operator, string $action): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => null,
            'action' => $action,
            'target_type' => 'admin_two_factor_credential',
            'target_id' => (string) $user->id,
            'metadata' => ['operator' => Str::limit($operator, 64), 'method' => 'server_cli'],
            'created_at' => now(),
        ]);
    }

    public function resetCredential(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $lockedUser = User::query()->whereKey($user->id)->where('role', UserRole::ADMIN->value)->lockForUpdate()->firstOrFail();
            abort_if($lockedUser->deactivated_at !== null, 422, 'Administrator nonaktif tidak dapat dipulihkan.');
            $credential = AdminTwoFactorCredential::query()->where('user_id', $lockedUser->id)->lockForUpdate()->first();

            if ($credential === null) {
                $credential = AdminTwoFactorCredential::query()->create(['user_id' => $lockedUser->id]);
            } else {
                $credential->forceFill([
                    'secret' => null,
                    'confirmed_at' => null,
                    'last_used_counter' => null,
                    'recovery_code_hashes' => null,
                ])->save();
            }

            $lockedUser->forceFill(['remember_token' => null])->save();
            if (config('session.driver') === 'database' && Schema::hasTable(config('session.table', 'sessions'))) {
                DB::table(config('session.table', 'sessions'))->where('user_id', $lockedUser->id)->delete();
            }

            $operator = $this->operatorIdentity();
            $this->auditRecovery($lockedUser, $operator, 'admin.two_factor.authenticator_reset');
            $this->auditRecovery($lockedUser, $operator, 'admin.two_factor.account_recovered');
        }, attempts: 3);
    }

    public function operatorIdentity(): string
    {
        if (! function_exists('posix_geteuid') || ! function_exists('posix_getpwuid')) {
            throw new \RuntimeException('POSIX process identity is unavailable; recovery is refused to avoid an unverifiable operator.');
        }

        $entry = posix_getpwuid(posix_geteuid());
        if (! is_array($entry) || ! is_string($entry['name'] ?? null) || $entry['name'] === '') {
            throw new \RuntimeException('Unable to verify the operating-system operator identity.');
        }

        return $entry['name'];
    }
}

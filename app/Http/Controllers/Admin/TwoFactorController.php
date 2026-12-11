<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminTwoFactorCredential;
use App\Models\User;
use App\Services\AdminTwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class TwoFactorController extends Controller
{
    public function setup(Request $request, AdminTwoFactor $twoFactor): Response|RedirectResponse
    {
        $user = $this->admin($request);
        abort_unless($user->hasVerifiedEmail(), 403);
        $credential = $user->adminTwoFactorCredential()->first();

        if ($credential?->confirmed_at !== null) {
            return redirect()->route('admin.two-factor.challenge');
        }

        $setupStarted = (bool) $request->session()->get(AdminTwoFactor::SETUP_STARTED_KEY, false)
            && $credential instanceof AdminTwoFactorCredential
            && $credential->secret !== null;

        return Inertia::render('Admin/TwoFactor/Setup', [
            'setupStarted' => $setupStarted,
            'manualKey' => $setupStarted ? $credential->secret : null,
            'qrCode' => $setupStarted ? $twoFactor->qrCode($user, $credential->secret) : null,
        ])->toResponse($request)->header('Cache-Control', 'no-store, private');
    }

    public function beginSetup(Request $request, AdminTwoFactor $twoFactor): RedirectResponse
    {
        $user = $this->admin($request);
        abort_unless($user->hasVerifiedEmail(), 403);
        $request->validate(['current_password' => ['required', 'current_password:web']]);

        DB::transaction(function () use ($user, $twoFactor): void {
            $lockedUser = User::query()->whereKey($user->id)->where('role', 'admin')->whereNull('deactivated_at')->lockForUpdate()->firstOrFail();
            $credential = AdminTwoFactorCredential::query()->where('user_id', $lockedUser->id)->lockForUpdate()->first();
            abort_if($credential?->confirmed_at !== null, 409, 'Authenticator sudah aktif.');
            $credential ??= new AdminTwoFactorCredential(['user_id' => $lockedUser->id]);
            $credential->forceFill([
                'user_id' => $lockedUser->id,
                'secret' => $twoFactor->newSecret(),
                'confirmed_at' => null,
                'last_used_counter' => null,
                'recovery_code_hashes' => null,
            ])->save();
        }, attempts: 3);

        $request->session()->put(AdminTwoFactor::SETUP_STARTED_KEY, true);

        return redirect()->route('admin.two-factor.setup');
    }

    public function confirmSetup(Request $request, AdminTwoFactor $twoFactor): Response
    {
        $user = $this->admin($request);
        $validated = $request->validate([
            'current_password' => ['required', 'current_password:web'],
            'authenticator_code' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
        ]);
        abort_unless((bool) $request->session()->get(AdminTwoFactor::SETUP_STARTED_KEY, false), 403);
        $codes = $twoFactor->makeRecoveryCodes();

        $credential = DB::transaction(function () use ($user, $twoFactor, $validated, $codes): AdminTwoFactorCredential {
            $lockedUser = User::query()->whereKey($user->id)->where('role', 'admin')->whereNull('deactivated_at')->whereNotNull('email_verified_at')->lockForUpdate()->firstOrFail();
            $credential = AdminTwoFactorCredential::query()->where('user_id', $lockedUser->id)->lockForUpdate()->firstOrFail();
            abort_if($credential->confirmed_at !== null, 409, 'Authenticator sudah aktif.');
            $counter = $twoFactor->verifyCode($credential, $validated['authenticator_code']);

            if ($counter === null) {
                throw ValidationException::withMessages(['authenticator_code' => 'Kode authenticator tidak valid.']);
            }

            $credential->forceFill([
                'confirmed_at' => now(),
                'last_used_counter' => $counter,
                'recovery_code_hashes' => $twoFactor->recoveryCredentialData($codes['hashes']),
            ])->save();
            $twoFactor->audit($lockedUser, 'admin.two_factor.enrolled', ['confirmed' => true]);
            $twoFactor->audit($lockedUser, 'admin.two_factor.confirmed', ['method' => 'totp']);

            return $credential->refresh();
        }, attempts: 3);

        $twoFactor->markFullyAuthenticated($request, $user, $credential);

        return Inertia::render('Admin/TwoFactor/RecoveryCodes', ['codes' => $codes['plain']])
            ->toResponse($request)->header('Cache-Control', 'no-store, private');
    }

    public function challenge(Request $request): Response|RedirectResponse
    {
        $user = $this->admin($request);
        if (app(AdminTwoFactor::class)->isFullyAuthenticated($request, $user)) {
            return redirect()->route('admin.index');
        }
        $credential = $user->adminTwoFactorCredential()->first();
        if (! $credential instanceof AdminTwoFactorCredential || $credential->confirmed_at === null) {
            return redirect()->route('admin.two-factor.setup');
        }

        return Inertia::render('Admin/TwoFactor/Challenge')->toResponse($request)->header('Cache-Control', 'no-store, private');
    }

    public function verifyChallenge(Request $request, AdminTwoFactor $twoFactor): RedirectResponse
    {
        $user = $this->admin($request);
        abort_unless((bool) $request->session()->get(AdminTwoFactor::PENDING_KEY, false), 403);
        $validated = $request->validate([
            'authenticator_code' => ['nullable', 'string', 'regex:/^[0-9]{6}$/', 'required_without:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:32', 'required_without:authenticator_code'],
        ]);

        $credential = DB::transaction(function () use ($user, $twoFactor, $validated): AdminTwoFactorCredential {
            $lockedUser = User::query()->whereKey($user->id)->where('role', 'admin')->whereNull('deactivated_at')->whereNotNull('email_verified_at')->lockForUpdate()->firstOrFail();
            $credential = AdminTwoFactorCredential::query()->where('user_id', $lockedUser->id)->lockForUpdate()->firstOrFail();
            abort_if($credential->confirmed_at === null || $credential->secret === null, 403);

            if (filled($validated['authenticator_code'] ?? null)) {
                $counter = $twoFactor->verifyCode($credential, (string) $validated['authenticator_code']);
                if ($counter === null) {
                    throw ValidationException::withMessages(['authenticator_code' => 'Kode authenticator tidak valid atau sudah digunakan.']);
                }
                $credential->forceFill(['last_used_counter' => $counter])->save();
            } elseif (! $twoFactor->consumeRecoveryCode($credential, (string) $validated['recovery_code'])) {
                throw ValidationException::withMessages(['recovery_code' => 'Recovery code tidak valid atau sudah digunakan.']);
            }

            return $credential->refresh();
        }, attempts: 3);

        $twoFactor->markFullyAuthenticated($request, $user, $credential);

        return redirect()->intended(route('admin.index'));
    }

    public function security(Request $request): Response
    {
        $user = $this->admin($request);

        return Inertia::render('Admin/TwoFactor/Security', [
            'enabled' => $user->adminTwoFactorCredential()->whereNotNull('confirmed_at')->exists(),
        ])->toResponse($request)->header('Cache-Control', 'no-store, private');
    }

    public function regenerateRecoveryCodes(Request $request, AdminTwoFactor $twoFactor): Response
    {
        $user = $this->admin($request);
        $validated = $request->validate([
            'current_password' => ['required', 'current_password:web'],
            'authenticator_code' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
        ]);
        $codes = $twoFactor->makeRecoveryCodes();

        $credential = DB::transaction(function () use ($user, $twoFactor, $validated, $codes): AdminTwoFactorCredential {
            $lockedUser = User::query()->whereKey($user->id)->where('role', 'admin')->whereNull('deactivated_at')->lockForUpdate()->firstOrFail();
            $credential = AdminTwoFactorCredential::query()->where('user_id', $lockedUser->id)->lockForUpdate()->firstOrFail();
            abort_if($credential->confirmed_at === null || $credential->secret === null, 403);
            $counter = $twoFactor->verifyCode($credential, $validated['authenticator_code']);
            if ($counter === null) {
                throw ValidationException::withMessages(['authenticator_code' => 'Kode authenticator tidak valid atau sudah digunakan.']);
            }

            $secret = $credential->secret;
            $credential->forceFill([
                'secret' => $secret,
                'last_used_counter' => $counter,
                'recovery_code_hashes' => $twoFactor->recoveryCredentialData($codes['hashes']),
            ])->save();
            $twoFactor->audit($lockedUser, 'admin.two_factor.recovery_codes_regenerated', ['codes_created' => count($codes['plain'])]);

            return $credential->refresh();
        }, attempts: 3);

        $request->session()->put(AdminTwoFactor::CREDENTIAL_FINGERPRINT_KEY, $twoFactor->credentialFingerprint($credential));
        $request->session()->regenerate();

        return Inertia::render('Admin/TwoFactor/RecoveryCodes', ['codes' => $codes['plain']])
            ->toResponse($request)->header('Cache-Control', 'no-store, private');
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->role === 'admin' && $user->deactivated_at === null, 403);

        return $user;
    }
}

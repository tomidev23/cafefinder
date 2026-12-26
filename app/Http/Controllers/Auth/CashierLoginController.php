<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureCurrentCashierSession;
use App\Models\User;
use App\Services\PostAuthRedirect;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CashierLoginController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/CashierLogin', [
            'status' => session('status'),
        ]);
    }

    /**
     * Authenticate a cashier using their store code, staff code, and PIN.
     */
    public function store(Request $request, Timebox $timebox, PostAuthRedirect $redirect): RedirectResponse
    {
        $this->countAttempt('cashier-login:ip:'.hash('sha256', (string) $request->ip()), 30);

        $validated = $request->validate([
            'store_code' => ['required', 'string', 'max:30'],
            'staff' => ['required', 'string', 'max:255'],
            'pin' => ['required', 'digits:6'],
        ]);

        $staffCode = Str::upper(trim($validated['staff']));
        $storeCode = Str::upper(trim($validated['store_code']));
        $identityKey = 'cashier-login:identity:'.hash('sha256', $storeCode.'|'.$staffCode);

        $this->countAttempt($identityKey, 5);

        $cashier = $timebox->call(function () use ($storeCode, $staffCode, $validated): ?User {
            $candidate = User::query()
                ->where('role', 'cashier')
                ->whereNull('deactivated_at')
                ->whereHas('cafe', fn (Builder $query) => $query->where('store_code', $storeCode)
                    ->whereNull('archived_at')->whereNull('suspended_at')->where('verification_status', 'approved'))
                ->where('staff_code', $staffCode)
                ->first();

            if (! $candidate?->cashier_pin) {
                Hash::make('000000');

                return null;
            }

            return Hash::check($validated['pin'], $candidate->cashier_pin) ? $candidate : null;
        }, (int) config('auth.timebox_duration', 200000));

        if (! $cashier) {
            throw ValidationException::withMessages([
                'pin' => 'Kode gerai, kode staf, atau PIN tidak valid.',
            ]);
        }

        RateLimiter::clear($identityKey);

        Auth::login($cashier);
        $request->session()->regenerate();
        $request->session()->put(EnsureCurrentCashierSession::SESSION_KEY, $cashier->cashierSessionFingerprint());

        return $redirect->to($request);
    }

    /**
     * Count each attempt before processing credentials.
     */
    private function countAttempt(string $key, int $maximumAttempts): void
    {
        if (RateLimiter::hit($key, 60) <= $maximumAttempts) {
            return;
        }

        $seconds = RateLimiter::availableIn($key);

        throw ValidationException::withMessages([
            'pin' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }
}

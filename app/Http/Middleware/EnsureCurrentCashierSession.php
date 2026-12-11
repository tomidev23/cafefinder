<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureCurrentCashierSession
{
    public const SESSION_KEY = 'cashier_pin_fingerprint';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && ($user->deactivated_at !== null
            || ($user->role === UserRole::CASHIER->value && $user->cafe?->archived_at !== null))) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw new AuthenticationException('Unauthenticated.', ['web'], route('login'));
        }

        if ($user instanceof User && $user->role === UserRole::CASHIER->value) {
            $fingerprint = $user->cashierSessionFingerprint();
            $stored = $request->session()->get(self::SESSION_KEY);

            if ($fingerprint === null || ! is_string($stored) || ! hash_equals($fingerprint, $stored)) {
                Auth::guard('web')->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                throw new AuthenticationException('Unauthenticated.', ['web'], route('login', ['role' => 'cashier']));
            }
        }

        return $next($request);
    }
}

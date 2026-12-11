<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\AdminTwoFactorCredential;
use App\Models\User;
use App\Services\AdminTwoFactor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminTwoFactor
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || $user->role !== UserRole::ADMIN->value) {
            return $next($request);
        }

        $twoFactor = app(AdminTwoFactor::class);
        $routeName = (string) $request->route()?->getName();
        $verificationRoute = in_array($routeName, [
            'verification.notice', 'verification.verify', 'verification.send', 'admin.logout', 'logout',
        ], true);

        if (! $user->hasVerifiedEmail()) {
            return $verificationRoute ? $next($request) : redirect()->route('verification.notice');
        }

        if ($twoFactor->isFullyAuthenticated($request, $user)) {
            $request->attributes->set(AdminTwoFactor::VALIDATED_USER_ATTRIBUTE, (int) $user->id);

            return $next($request);
        }

        if (! (bool) $request->session()->get(AdminTwoFactor::PENDING_KEY, false)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('admin.login');
        }

        if ((int) $request->session()->get(AdminTwoFactor::PENDING_EXPIRES_KEY, 0) < now()->timestamp) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('admin.login')->withErrors(['email' => 'Sesi autentikasi berakhir. Silakan login kembali.']);
        }

        if ($verificationRoute || $routeName === 'admin.logout') {
            return $next($request);
        }

        $credential = $user->adminTwoFactorCredential()->first();
        $confirmed = $credential instanceof AdminTwoFactorCredential && $credential->confirmed_at !== null;
        $allowedRoute = $confirmed
            ? in_array($routeName, ['admin.two-factor.challenge', 'admin.two-factor.verify'], true)
            : in_array($routeName, ['admin.two-factor.setup', 'admin.two-factor.setup.begin', 'admin.two-factor.setup.confirm'], true);

        return $allowedRoute
            ? $next($request)
            : redirect()->route($confirmed ? 'admin.two-factor.challenge' : 'admin.two-factor.setup');
    }
}

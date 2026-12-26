<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\PostAuthRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        if ($request->query('role') === 'cashier') {
            return redirect()->route('login.cashier.create');
        }

        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            'error' => session('error'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request, PostAuthRedirect $redirect): RedirectResponse
    {
        $request->authenticateForPublicLogin();

        $user = Auth::user();
        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        $role = (string) $user->role;

        $request->session()->regenerate();

        $response = $redirect->to($request);

        if ($role === 'owner' && ! $user->ownedCafe) {
            $response->with('status', 'Cafe belum terhubung. Akses operasional tersedia setelah onboarding atau provisioning yang terotorisasi.');
        }

        return $response;
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}

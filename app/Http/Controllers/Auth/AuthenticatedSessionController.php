<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\PostAuthRedirect;
use App\Services\AdminTwoFactor;
use App\Enums\UserRole;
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
    public function create(): Response
    {
        $store = [
            'code' => '',
            'name' => 'Terminal CafeFinder',
            'branch' => '',
            'address' => '',
            'terminal' => 'POS Terminal',
            'shift' => '',
            'image' => '/images/cafe-placeholder.svg',
        ];

        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            'error' => session('error'),
            'store' => $store,
            'cashiers' => [],

        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request, PostAuthRedirect $redirect, AdminTwoFactor $twoFactor): RedirectResponse
    {
        $request->authenticate();

        $user = Auth::user();
        if (! $user instanceof User) {
            abort(401);
        }

        $role = (string) $user->role;
        $requestedRole = $request->input('role');

        if (is_string($requestedRole) && $requestedRole !== '' && $role !== $requestedRole) {
            Auth::guard('web')->logout();

            $message = match ($role) {
                'owner' => 'Akun ini terdaftar sebagai Pemilik Kafe. Silakan login melalui tab Pemilik Kafe.',
                'visitor' => 'Akun ini terdaftar sebagai Penikmat Kopi. Silakan login melalui tab Penikmat Kopi.',
                'cashier' => 'Akun ini terdaftar sebagai Kasir POS. Silakan login melalui tab Kasir POS.',
                default => 'Akun ini tidak sesuai dengan portal login yang dipilih.',
            };

            throw ValidationException::withMessages([
                'email' => $message,
            ]);
        }

        if ($role === UserRole::ADMIN->value) {
            return redirect()->to($twoFactor->beginPasswordStage($request, $user));
        }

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

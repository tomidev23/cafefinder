<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\PostAuthRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ConfirmablePasswordController extends Controller
{
    /**
     * Show the confirm password view.
     */
    public function show(): Response
    {
        return Inertia::render('Auth/ConfirmPassword');
    }

    /**
     * Confirm the user's password.
     */
    public function store(Request $request, PostAuthRedirect $redirect): RedirectResponse
    {
        if (! Auth::guard('web')->validate([
            'email' => $request->user()->email,
            'password' => $request->password,
        ])) {
            throw ValidationException::withMessages([
                'password' => __('auth.password'),
            ]);
        }

        $request->session()->put('auth.password_confirmed_at', time());

        $intendedPath = parse_url((string) $request->session()->get('url.intended'), PHP_URL_PATH);
        $response = $redirect->to($request, route('dashboard', absolute: false));

        if ($intendedPath === route('admin.monetization.manual-payments.accounts.index', absolute: false)) {
            $response->with('adminStatus', 'Kata sandi telah dikonfirmasi. Formulir rekening belum disimpan; isi ulang dan kirim ulang formulir untuk melanjutkan.');
        }

        return $response;
    }
}

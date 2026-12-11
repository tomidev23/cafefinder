<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\User;
use App\Services\VisitorAnonymizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $user instanceof User && $user->requiresEmailVerification(),
            'status' => session('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request, VisitorAnonymizer $anonymizer): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        if ($user instanceof User && $user->role === 'owner') {
            DB::transaction(function () use ($user): void {
                $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $cafe = $lockedUser->ownedCafe()->lockForUpdate()->first();

                if ($cafe && (DB::table('pos_sessions')->where('cafe_id', $cafe->id)->where('status', 'open')->exists()
                    || DB::table('orders')->where('cafe_id', $cafe->id)->whereIn('status', ['held', 'pending'])->exists()
                    || DB::table('reservations')->where('cafe_id', $cafe->id)->whereIn('status', ['pending', 'confirmed'])->exists())) {
                    throw ValidationException::withMessages(['password' => 'Selesaikan shift, order aktif, dan reservasi tertunda sebelum menonaktifkan owner.']);
                }

                $lockedUser->forceFill(['deactivated_at' => now(), 'remember_token' => Str::random(60)])->save();
            }, attempts: 3);
            Auth::logout();
        } elseif ($user instanceof User && $user->role === 'admin') {
            throw ValidationException::withMessages(['password' => 'Akun administrator tidak dapat dihapus melalui profil.']);
        } elseif ($user instanceof User && $user->role === 'visitor') {
            $anonymizer->anonymize($user);
            Auth::guard('web')->logoutCurrentDevice();
        } else {
            throw ValidationException::withMessages(['password' => 'Akun ini tidak dapat dihapus melalui profil.']);
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}

<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:'.User::class,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'role' => 'nullable|in:visitor,owner',
            'cafe_name' => [
                'exclude_unless:role,owner',
                'nullable',
                'required_with:cafe_area,cafe_address,cafe_latitude,cafe_longitude',
                'string',
                'max:255',
            ],
            'cafe_area' => [
                'exclude_unless:role,owner',
                'nullable',
                'required_with:cafe_name,cafe_address,cafe_latitude,cafe_longitude',
                'string',
                'max:120',
            ],
            'cafe_address' => [
                'exclude_unless:role,owner',
                'nullable',
                'required_with:cafe_name,cafe_area,cafe_latitude,cafe_longitude',
                'string',
                'max:500',
            ],
            'cafe_latitude' => [
                'exclude_unless:role,owner',
                'nullable',
                'required_with:cafe_name,cafe_area,cafe_address,cafe_longitude',
                'numeric',
                'between:-90,90',
            ],
            'cafe_longitude' => [
                'exclude_unless:role,owner',
                'nullable',
                'required_with:cafe_name,cafe_area,cafe_address,cafe_latitude',
                'numeric',
                'between:-180,180',
            ],
        ]);

        $role = $validated['role'] ?? 'visitor';

        $user = DB::transaction(function () use ($validated, $role): User {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'role' => $role,
                'email_verified_at' => now(),
            ]);

            if ($role === 'owner' && isset($validated['cafe_name'])) {
                $storeCode = $this->nextStoreCode();
                $user->ownedCafe()->create([
                    'store_code' => $storeCode,
                    'name' => $validated['cafe_name'],
                    'slug' => Str::slug($validated['cafe_name']).'-'.Str::lower(Str::random(5)),
                    'area' => $validated['cafe_area'],
                    'address' => $validated['cafe_address'],
                    'latitude' => $validated['cafe_latitude'],
                    'longitude' => $validated['cafe_longitude'],
                    'is_open' => true,
                    'image' => '/images/cafe-placeholder.svg',
                ]);
                $user->update(['store_code' => $storeCode]);
            }

            return $user;
        });

        event(new Registered($user));

        Auth::login($user);

        $status = $user->store_code
            ? "Cafe berhasil didaftarkan. Kode gerai Anda: {$user->store_code}."
            : ($role === 'owner'
                ? 'Akun owner berhasil dibuat tanpa cafe. Hubungi administrator untuk provisioning sebelum mengakses fitur operasional.'
                : null);

        $fallback = $role === 'owner' && ! $user->store_code
            ? route('profile.edit', absolute: false)
            : route('dashboard.role', ['role' => $user->role], absolute: false);
        $intended = $request->session()->pull('url.intended');

        $target = ($intended && $this->isIntendedAllowedForRole($intended, (string) $user->role))
            ? $intended
            : $fallback;

        return redirect($target)->with('status', $status);
    }

    private function isIntendedAllowedForRole(string $url, string $role): bool
    {
        $path = parse_url($url, PHP_URL_PATH) ?: '';

        if (str_starts_with($path, '/dashboard/')) {
            return str_starts_with($path, "/dashboard/{$role}");
        }

        if ($path === '/pos') {
            return in_array($role, ['owner', 'cashier'], true);
        }

        return true;
    }

    private function nextStoreCode(): string
    {
        do {
            $storeCode = 'CF-'.Str::upper(Str::random(6));
        } while (Cafe::query()->where('store_code', $storeCode)->exists());

        return $storeCode;
    }
}

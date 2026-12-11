<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('access-admin', fn ($user): bool => $user instanceof User
            && $user->role === UserRole::ADMIN->value
            && $user->deactivated_at === null
            && $user->hasVerifiedEmail());

        RateLimiter::for('public-cafes', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('public-geocoding', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
        RateLimiter::for('public-routing', fn (Request $request) => [
            Limit::perMinute(20)->by($request->ip()),
            Limit::perMinute(120)->by('application'),
        ]);

        Vite::prefetch(concurrency: 3);
    }
}

<?php

namespace App\Providers;

use App\Contracts\SubscriptionPaymentGateway;
use App\Enums\UserRole;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\User;
use App\Policies\CafePromotionPolicy;
use App\Services\AdminTwoFactor;
use App\Services\Payments\MidtransSnapGateway;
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
        $this->app->bind(SubscriptionPaymentGateway::class, MidtransSnapGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(CafePromotion::class, CafePromotionPolicy::class);
        Gate::define('access-admin', fn ($user): bool => $user instanceof User
            && $user->role === UserRole::ADMIN->value
            && $user->deactivated_at === null
            && $user->hasVerifiedEmail()
            && request()->attributes->get(AdminTwoFactor::VALIDATED_USER_ATTRIBUTE) === (int) $user->id);

        Gate::define('manage-subscription', fn ($user): bool => $user instanceof User
            && $user->role === UserRole::OWNER_CAFFE->value
            && $user->deactivated_at === null
            && $user->hasVerifiedEmail());

        RateLimiter::for('public-cafes', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('public-geocoding', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
        RateLimiter::for('public-routing', fn (Request $request) => [
            Limit::perMinute(20)->by($request->ip()),
            Limit::perMinute(120)->by('application'),
        ]);
        RateLimiter::for('cafe-profile-media', function (Request $request) {
            if (! $request->files->has('image')) {
                return Limit::none();
            }

            $ownerId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');

            return [
                Limit::perMinute(5)->by('cafe-profile-media:owner:'.$ownerId),
                Limit::perMinute(20)->by('cafe-profile-media:ip:'.($request->ip() ?? 'unknown')),
            ];
        });
        RateLimiter::for('cafe-promotion-media', function (Request $request) {
            $ownerId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');
            $cafeId = (string) (Cafe::query()->where('owner_id', $ownerId)->value('id') ?? 'unknown');

            return [
                Limit::perMinute(5)->by('cafe-promotion-media:owner:'.$ownerId.':cafe:'.$cafeId),
                Limit::perMinute(20)->by('cafe-promotion-media:ip:'.($request->ip() ?? 'unknown')),
            ];
        });
        RateLimiter::for('admin-actions', fn (Request $request) => Limit::perMinute(10)
            ->by('admin-actions:'.($request->user()?->getAuthIdentifier() ?? 'guest').':'.$request->ip()));
        RateLimiter::for('admin-two-factor', fn (Request $request) => Limit::perMinute(5)
            ->by('admin-two-factor:'.($request->user()?->getAuthIdentifier() ?? 'guest').':'.$request->ip()));
        RateLimiter::for('subscription-actions', fn (Request $request) => Limit::perMinute(5)
            ->by('subscription:'.($request->user()?->getAuthIdentifier() ?? 'guest').':'.$request->ip()));
        RateLimiter::for('subscription-billing', fn (Request $request) => Limit::perMinute(5)
            ->by('subscription-billing:'.($request->user()?->getAuthIdentifier() ?? 'guest').':'.$request->ip()));
        RateLimiter::for('subscription-webhooks', fn (Request $request) => Limit::perMinute(300)
            ->by('subscription-webhook:'.$request->ip()));

        Vite::prefetch(concurrency: 3);
    }
}

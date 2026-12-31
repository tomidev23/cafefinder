<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => fn () => $request->user()?->only([
                    'name',
                    'email',
                    'role',
                    'email_verified_at',
                ]),
            ],
            'flash' => [
                'adminStatus' => fn () => $request->session()->get('adminStatus'),
            ],
            'subscriptionBilling' => [
                'manualPaymentsEnabled' => fn () => (bool) config('subscription_billing.enabled', false)
                    && (bool) config('subscription_billing.manual_payments_enabled', false),
            ],
        ];
    }
}

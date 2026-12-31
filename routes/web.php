<?php

use App\Enums\UserRole;
use App\Http\Controllers\Admin\AdministrativeActionsController;
use App\Http\Controllers\Admin\CafesController;
use App\Http\Controllers\Admin\ManualSubscriptionPaymentController;
use App\Http\Controllers\Admin\MonetizationController;
use App\Http\Controllers\Admin\OverviewController;
use App\Http\Controllers\Admin\PlatformSettingsController;
use App\Http\Controllers\Admin\PosSessionsController;
use App\Http\Controllers\Admin\ReportsController;
use App\Http\Controllers\Admin\ReservationsController;
use App\Http\Controllers\Admin\ReviewsController;
use App\Http\Controllers\Admin\TransactionsController;
use App\Http\Controllers\Admin\TwoFactorController;
use App\Http\Controllers\Admin\UsersController;
use App\Http\Controllers\Media\CafeProfileImageController;
use App\Http\Controllers\Media\MenuItemImageController;
use App\Http\Controllers\Owner\CafeProfileController;
use App\Http\Controllers\Owner\CafePromotionController;
use App\Http\Controllers\Owner\CafePromotionImageController;
use App\Http\Controllers\Owner\CashierStaffController;
use App\Http\Controllers\Owner\DeviceController;
use App\Http\Controllers\Owner\MenuItemMediaController;
use App\Http\Controllers\Owner\MerchantQrisSettingsController;
use App\Http\Controllers\Owner\OperatingHoursController;
use App\Http\Controllers\Owner\ReservationManagementController;
use App\Http\Controllers\Owner\ScheduleController;
use App\Http\Controllers\Owner\SubscriptionBillingController;
use App\Http\Controllers\Owner\SubscriptionDashboardController;
use App\Http\Controllers\Owner\SubscriptionDowngradePromotionController;
use App\Http\Controllers\Owner\SubscriptionInsightsController;
use App\Http\Controllers\Owner\SubscriptionLifecycleController;
use App\Http\Controllers\Pos\CheckoutController;
use App\Http\Controllers\Pos\OperationsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Visitor\FavoriteController;
use App\Http\Controllers\Visitor\OrderController;
use App\Http\Controllers\Visitor\ReservationController;
use App\Http\Controllers\Visitor\ReviewController;
use App\Http\Middleware\EnsureRoleEmailIsVerified;
use App\Models\User;
use App\Services\CafePageData;
use App\Services\SubscriptionCatalog;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
        'homeData' => app(CafePageData::class)->home(),
    ]);
});

Route::get('/pricing', function (SubscriptionCatalog $catalog) {
    return Inertia::render('Pricing', ['plans' => $catalog->publicPlans()]);
})->name('pricing');

Route::get('/media/cafes/{cafe}/profile/{mediaAsset}/{variant?}', [CafeProfileImageController::class, 'show'])
    ->whereNumber('cafe')
    ->whereUlid('mediaAsset')
    ->whereIn('variant', ['thumbnail', 'standard'])
    ->name('media.cafe-profile.show');

Route::get('/media/menu-items/{menuItem}/{mediaAsset}/{variant?}', [MenuItemImageController::class, 'show'])
    ->whereNumber('menuItem')
    ->whereUlid('mediaAsset')
    ->whereIn('variant', ['thumbnail', 'standard'])
    ->middleware('throttle:menu-media-delivery')
    ->name('media.menu-item.show');

Route::get('/media/promotions/{promotion}/{mediaAsset}/{variant?}', [CafePromotionImageController::class, 'publicShow'])
    ->whereNumber('promotion')
    ->whereUlid('mediaAsset')
    ->whereIn('variant', ['thumbnail', 'standard'])
    ->middleware('throttle:menu-media-delivery')
    ->name('media.promotion.show');

Route::middleware(['auth', EnsureRoleEmailIsVerified::class])->group(function () {

    Route::get('/dashboard', function () {
        $user = Auth::user();

        abort_unless($user, 401);

        $role = $user->role ?? UserRole::VISITOR;

        if ($role instanceof UserRole) {
            $role = $role->value;
        }

        return redirect()->route('dashboard.role', [
            'role' => $role,
        ]);
    })->name('dashboard');

    Route::get('/dashboard/{role}', function (string $role, CafePageData $pageData) {
        $allowedRoles = array_map(
            fn (UserRole $userRole) => $userRole->value,
            UserRole::cases()
        );

        if (! in_array($role, $allowedRoles, true)) {
            abort(404);
        }

        $user = Auth::user();

        abort_unless($user, 401);

        $userRole = $user->role ?? UserRole::VISITOR;

        if ($userRole instanceof UserRole) {
            $userRole = $userRole->value;
        }

        if ($userRole !== $role) {
            abort(403, 'Dashboard ini tidak tersedia untuk role Anda.');
        }

        if ($role === UserRole::CASHIER->value) {
            return redirect()->route('pos');
        }

        if ($role === UserRole::ADMIN->value) {
            return redirect()->route('admin.index');
        }

        $cafeId = null;
        $storeCode = null;

        if ($role === UserRole::OWNER_CAFFE->value) {
            $cafe = $pageData->cafeForUser($user);
            abort_unless($cafe, 404);
            $cafeId = $cafe->id;
            $storeCode = $cafe->store_code;
        }

        $cashiers = $role === UserRole::OWNER_CAFFE->value
            ? User::query()
                ->where('role', 'cashier')
                ->where('cafe_id', $cafeId)
                ->orderBy('staff_code')
                ->get([
                    'id',
                    'name',
                    'email',
                    'staff_code',
                    'phone',
                    'shift',
                    'cashier_pin',
                    'pos_permissions',
                ])
                ->map(fn (User $cashier) => [
                    'id' => $cashier->id,
                    'name' => $cashier->name,
                    'email' => $cashier->email,
                    'staff_code' => $cashier->staff_code,
                    'phone' => $cashier->phone,
                    'shift' => $cashier->shift,
                    'hasPin' => $cashier->cashier_pin !== null,
                    'privileges' => $cashier->effectivePosPermissions(),
                ])
                ->values()
            : [];

        $pageDataProps = [];

        if ($role === UserRole::VISITOR->value) {
            $pageDataProps = $pageData->visitor($user);
            $selectedCafe = request()->query('cafe');
            $pageDataProps['selectedCafe'] = is_string($selectedCafe) && strlen($selectedCafe) <= 150
                ? $pageData->visitorCafeByIdentifier($selectedCafe)
                : null;
        } elseif ($role === UserRole::OWNER_CAFFE->value) {
            $pageDataProps = $pageData->owner($user);
        }

        return Inertia::render('Dashboard', [
            'role' => $role,
            'tab' => request()->query('tab', 'orders'),
            'selectedCafeSlug' => request()->query('cafe'),
            'selectedMenuItemId' => request()->query('menu'),
            'cashiers' => $cashiers,
            'storeCode' => $storeCode,
            'flashStatus' => session('status'),
            ...$pageDataProps,
        ]);
    })
        ->whereIn(
            'role',
            array_map(
                fn (UserRole $userRole) => $userRole->value,
                UserRole::cases()
            )
        )
        ->name('dashboard.role');

    Route::middleware('can:access-admin')->prefix('admin')->name('admin.')->group(function (): void {
        Route::get('/', OverviewController::class)->name('index');
        Route::get('/users', [UsersController::class, 'index'])->name('users.index');
        Route::get('/users/{user}', [UsersController::class, 'show'])->whereNumber('user')->name('users.show');
        Route::get('/cafes', [CafesController::class, 'index'])->name('cafes.index');
        Route::get('/cafes/{cafe}', [CafesController::class, 'show'])->whereNumber('cafe')->name('cafes.show');
        Route::get('/transactions', [TransactionsController::class, 'index'])->name('transactions.index');
        Route::get('/transactions/{order}', [TransactionsController::class, 'show'])->whereNumber('order')->name('transactions.show');
        Route::get('/reservations', [ReservationsController::class, 'index'])->name('reservations.index');
        Route::get('/reservations/{reservation}', [ReservationsController::class, 'show'])->whereNumber('reservation')->name('reservations.show');
        Route::get('/pos-sessions', [PosSessionsController::class, 'index'])->name('pos-sessions.index');
        Route::get('/pos-sessions/{session}', [PosSessionsController::class, 'show'])->whereNumber('session')->name('pos-sessions.show');
        Route::get('/reviews', [ReviewsController::class, 'index'])->name('reviews.index');
        Route::get('/reviews/{review}', [ReviewsController::class, 'show'])->whereNumber('review')->name('reviews.show');
        Route::patch('/reviews/{review}/hide', [ReviewsController::class, 'hide'])->whereNumber('review')->middleware('throttle:admin-actions')->name('reviews.hide');
        Route::patch('/reviews/{review}/restore', [ReviewsController::class, 'restore'])->whereNumber('review')->middleware('throttle:admin-actions')->name('reviews.restore');
        Route::patch('/review-replies/{reply}/hide', [ReviewsController::class, 'hideReply'])->whereNumber('reply')->middleware('throttle:admin-actions')->name('review-replies.hide');
        Route::patch('/review-replies/{reply}/restore', [ReviewsController::class, 'restoreReply'])->whereNumber('reply')->middleware('throttle:admin-actions')->name('review-replies.restore');
        Route::get('/reports', [ReportsController::class, 'index'])->name('reports.index');
        Route::get('/reports/export', [ReportsController::class, 'export'])->name('reports.export');
        Route::get('/monetization', [MonetizationController::class, 'overview'])->name('monetization.index');
        Route::get('/monetization/subscriptions', [MonetizationController::class, 'subscriptions'])->name('monetization.subscriptions.index');
        Route::get('/monetization/subscriptions/{subscription}', [MonetizationController::class, 'subscription'])->whereNumber('subscription')->name('monetization.subscriptions.show');
        Route::get('/monetization/plans', [MonetizationController::class, 'plans'])->name('monetization.plans.index');
        Route::get('/monetization/manual-payments/accounts', [ManualSubscriptionPaymentController::class, 'accounts'])->name('monetization.manual-payments.accounts.index');
        Route::post('/monetization/manual-payments/accounts', [ManualSubscriptionPaymentController::class, 'storeAccount'])->middleware(['password.confirm', 'throttle:admin-actions'])->name('monetization.manual-payments.accounts.store');
        Route::patch('/monetization/manual-payments/accounts/{account}/availability', [ManualSubscriptionPaymentController::class, 'availability'])->whereNumber('account')->middleware(['password.confirm', 'throttle:admin-actions'])->name('monetization.manual-payments.accounts.availability');
        Route::get('/monetization/manual-payments', [ManualSubscriptionPaymentController::class, 'queue'])->name('monetization.manual-payments.index');
        Route::get('/monetization/manual-payments/{submission}', [ManualSubscriptionPaymentController::class, 'detail'])->whereNumber('submission')->name('monetization.manual-payments.show');
        Route::get('/monetization/manual-payments/{submission}/proof', [ManualSubscriptionPaymentController::class, 'proof'])->whereNumber('submission')->name('monetization.manual-payments.proof')->middleware('throttle:menu-media-delivery');
        Route::post('/monetization/manual-payments/{submission}/approve', [ManualSubscriptionPaymentController::class, 'approve'])->whereNumber('submission')->middleware(['password.confirm', 'throttle:admin-actions'])->name('monetization.manual-payments.approve');
        Route::post('/monetization/manual-payments/{submission}/reject', [ManualSubscriptionPaymentController::class, 'reject'])->whereNumber('submission')->middleware(['password.confirm', 'throttle:admin-actions'])->name('monetization.manual-payments.reject');
        Route::patch('/monetization/plans/{plan}', [MonetizationController::class, 'updatePlan'])->whereNumber('plan')->middleware(['password.confirm', 'throttle:admin-actions'])->name('monetization.plans.update');
        Route::post('/monetization/plans/{plan}/prices', [MonetizationController::class, 'createPrice'])->whereNumber('plan')->middleware(['password.confirm', 'throttle:admin-actions'])->name('monetization.plans.prices.store');
        Route::get('/monetization/invoices', [MonetizationController::class, 'invoices'])->name('monetization.invoices.index');
        Route::get('/monetization/invoices/{invoice}', [MonetizationController::class, 'invoice'])->whereNumber('invoice')->name('monetization.invoices.show');
        Route::get('/monetization/payments', [MonetizationController::class, 'payments'])->name('monetization.payments.index');
        Route::get('/monetization/payments/{payment}', [MonetizationController::class, 'payment'])->whereNumber('payment')->name('monetization.payments.show');
        Route::get('/monetization/reconciliation', [MonetizationController::class, 'reconciliation'])->name('monetization.reconciliation.index');
        Route::get('/monetization/export', [MonetizationController::class, 'export'])->name('monetization.export');
        Route::get('/settings', PlatformSettingsController::class)->name('settings.index');
        Route::get('/security', [TwoFactorController::class, 'security'])->name('security');
        Route::patch('/users/{user}/activate', [AdministrativeActionsController::class, 'activateUser'])->whereNumber('user')->middleware('throttle:admin-actions')->name('users.activate');
        Route::patch('/users/{user}/deactivate', [AdministrativeActionsController::class, 'deactivateUser'])->whereNumber('user')->middleware('throttle:admin-actions')->name('users.deactivate');
        Route::patch('/cafes/{cafe}/approve', [AdministrativeActionsController::class, 'approveCafe'])->whereNumber('cafe')->middleware('throttle:admin-actions')->name('cafes.approve');
        Route::patch('/cafes/{cafe}/suspend', [AdministrativeActionsController::class, 'suspendCafe'])->whereNumber('cafe')->middleware('throttle:admin-actions')->name('cafes.suspend');
        Route::patch('/cafes/{cafe}/unsuspend', [AdministrativeActionsController::class, 'unsuspendCafe'])->whereNumber('cafe')->middleware('throttle:admin-actions')->name('cafes.unsuspend');
        Route::patch('/cafes/{cafe}/archive', [AdministrativeActionsController::class, 'archiveCafe'])->whereNumber('cafe')->middleware('throttle:admin-actions')->name('cafes.archive');
        Route::patch('/cafes/{cafe}/restore', [AdministrativeActionsController::class, 'restoreCafe'])->whereNumber('cafe')->middleware('throttle:admin-actions')->name('cafes.restore');
        Route::get('/audit-logs', [AdministrativeActionsController::class, 'auditIndex'])->name('audit.index');
        Route::get('/audit-logs/{log}', [AdministrativeActionsController::class, 'auditShow'])->whereNumber('log')->name('audit.show');
    });

    Route::get('/pos', function (CafePageData $pageData) {
        $user = Auth::user();

        abort_unless($user, 401);

        $role = $user->role instanceof UserRole
            ? $user->role->value
            : $user->role;

        abort_unless(in_array($role, ['owner', 'cashier'], true), 403);

        $cafe = $pageData->cafeForUser($user);
        abort_unless($cafe, 404);
        Gate::authorize('viewPos', $cafe);

        $store = [
            'code' => $cafe->store_code,
            'name' => $cafe->name,
            'branch' => $cafe->area ?? '',
            'address' => $cafe->address ?? '',
            'terminal' => 'POS Terminal',
            'shift' => $user->shift ?? '',
            'image' => $cafe->image ?? '/images/cafe-placeholder.svg',
        ];

        return Inertia::render('POS/Terminal', [
            'store' => $store,
            'cashier' => [
                'name' => $user->name,
                'staff_code' => $user->staff_code,
                'shift' => $user->shift ?? '',
            ],
            'preview' => $role === 'owner',
            'checkoutRecoveryScope' => $role === 'cashier'
                ? hash_hmac('sha256', "pos-recovery:{$cafe->id}:{$user->id}", config('app.key'))
                : null,
            'posData' => $pageData->pos($user),
        ]);
    })->name('pos');

    if (app()->environment(['local', 'testing'])) {
        Route::get('/__dev/pos-payment-prototype', function () {
            $user = Auth::user();
            abort_unless($user && in_array($user->role instanceof UserRole ? $user->role->value : $user->role, ['owner', 'cashier'], true), 403);

            $cafe = app(CafePageData::class)->cafeForUser($user);
            abort_unless($cafe, 404);
            Gate::authorize('viewPos', $cafe);

            return Inertia::render('Dev/PosPaymentPrototype', ['totalMinor' => 10_000_000]);
        })->name('pos.payment-prototype');
    }

    Route::prefix('pos')->name('pos.')->group(function () {
        Route::post('/checkout', CheckoutController::class)->name('checkout');
        Route::get('/checkout/{reference}', [OperationsController::class, 'recover'])->name('checkout.recover');
        Route::get('/held-orders', [OperationsController::class, 'heldOrders'])->name('held.index');
        Route::post('/held-orders', [OperationsController::class, 'hold'])->name('held.store');
        Route::get('/held-orders/{order}', [OperationsController::class, 'restore'])->whereNumber('order')->name('held.show');
        Route::get('/transactions', [OperationsController::class, 'history'])->name('transactions');
        Route::get('/transactions/{order}/receipt', [OperationsController::class, 'receipt'])->whereNumber('order')->name('receipt');
        Route::get('/shift', [OperationsController::class, 'shift'])->name('shift.show');
        Route::post('/shift', [OperationsController::class, 'openShift'])->name('shift.open');
        Route::post('/shift/{shift}/close', [OperationsController::class, 'closeShift'])->whereNumber('shift')->name('shift.close');
    });

    Route::post('/owner/cashiers', [CashierStaffController::class, 'store'])
        ->name('owner.cashiers.store');
    Route::patch('/owner/cashiers/{staff_code}/shift', [CashierStaffController::class, 'updateShift'])
        ->name('owner.cashiers.shift');
    Route::patch('/owner/cashiers/{staff_code}/pin', [CashierStaffController::class, 'resetPin'])
        ->name('owner.cashiers.pin');
    Route::delete('/owner/cashiers/{staff_code}', [CashierStaffController::class, 'destroy'])
        ->name('owner.cashiers.destroy');

    Route::post('/owner/cafe/archive', [CafeProfileController::class, 'archive'])->name('owner.cafe.archive');
    Route::get('/owner/payment-settings', function () {
        abort_unless(Auth::user()?->role === UserRole::OWNER_CAFFE->value, 403);

        return redirect()->route('dashboard.role', ['role' => 'owner', 'view' => 'payments']);
    })->name('owner.payment-settings');
    Route::post('/owner/payment-settings/qris/instruments', [MerchantQrisSettingsController::class, 'store'])
        ->middleware(['throttle:media-uploads', 'password.confirm'])->name('owner.payment-settings.qris.store');
    Route::post('/owner/payment-settings/qris/instruments/{instrument}/activate', [MerchantQrisSettingsController::class, 'activate'])
        ->whereUlid('instrument')->middleware(['throttle:subscription-actions', 'password.confirm'])->name('owner.payment-settings.qris.activate');
    Route::delete('/owner/payment-settings/qris/instruments/{instrument}', [MerchantQrisSettingsController::class, 'revoke'])
        ->whereUlid('instrument')->middleware(['throttle:subscription-actions', 'password.confirm'])->name('owner.payment-settings.qris.revoke');
    Route::get('/owner/payment-settings/qris/instruments/{instrument}/preview', [MerchantQrisSettingsController::class, 'preview'])
        ->whereUlid('instrument')->middleware('throttle:menu-media-delivery')->name('owner.payment-settings.qris.preview');
    Route::middleware('can:manage-subscription')->prefix('owner/subscription')->name('owner.subscription.')->group(function (): void {
        Route::get('/dashboard', SubscriptionDashboardController::class)->name('dashboard');
        Route::get('/', [SubscriptionLifecycleController::class, 'show'])->name('show');
        Route::get('/insights', SubscriptionInsightsController::class)->name('insights');
        Route::get('/invoices', [SubscriptionBillingController::class, 'index'])->name('invoices.index');
        Route::get('/payments', [SubscriptionBillingController::class, 'payments'])->name('payments.index');
        Route::post('/invoices', [SubscriptionBillingController::class, 'store'])
            ->middleware('throttle:subscription-billing')->name('invoices.store');
        Route::get('/invoices/{invoice}', [SubscriptionBillingController::class, 'show'])->whereNumber('invoice')->name('invoices.show');
        Route::post('/invoices/{invoice}/payments', [SubscriptionBillingController::class, 'startPayment'])
            ->whereNumber('invoice')->middleware('throttle:subscription-billing')->name('invoices.payments.store');
        Route::get('/invoices/{invoice}/manual-payment', [SubscriptionBillingController::class, 'manualPaymentOptions'])->whereNumber('invoice')->name('invoices.manual-payment.show');
        Route::post('/invoices/{invoice}/manual-payment', [SubscriptionBillingController::class, 'submitManualPayment'])->whereNumber('invoice')->middleware('throttle:subscription-billing')->name('invoices.manual-payment.store');
        Route::get('/manual-payments/{submission}/proof', [SubscriptionBillingController::class, 'manualPaymentProof'])->whereNumber('submission')->middleware('throttle:menu-media-delivery')->name('manual-payments.proof');
        Route::post('/trial', [SubscriptionLifecycleController::class, 'startTrial'])
            ->middleware('throttle:subscription-actions')->name('trial.start');
        Route::patch('/cancellation', [SubscriptionLifecycleController::class, 'scheduleCancellation'])
            ->middleware('throttle:subscription-actions')->name('cancellation.schedule');
        Route::delete('/cancellation', [SubscriptionLifecycleController::class, 'withdrawCancellation'])
            ->middleware('throttle:subscription-actions')->name('cancellation.withdraw');
        Route::patch('/downgrade', [SubscriptionLifecycleController::class, 'scheduleDowngrade'])
            ->middleware('throttle:subscription-actions')->name('downgrade.schedule');
        Route::delete('/downgrade', [SubscriptionLifecycleController::class, 'cancelScheduledDowngrade'])
            ->middleware('throttle:subscription-actions')->name('downgrade.cancel');
        Route::get('/downgrade/promotion-selection', [SubscriptionDowngradePromotionController::class, 'show'])
            ->name('downgrade.promotions.show');
        Route::get('/downgrade/promotion-selection/candidates', [SubscriptionDowngradePromotionController::class, 'candidates'])
            ->name('downgrade.promotions.candidates');
        Route::put('/downgrade/promotion-selection', [SubscriptionDowngradePromotionController::class, 'update'])
            ->middleware('throttle:subscription-actions')->name('downgrade.promotions.update');
        Route::delete('/downgrade/promotion-selection', [SubscriptionDowngradePromotionController::class, 'destroy'])
            ->middleware('throttle:subscription-actions')->name('downgrade.promotions.destroy');
    });
    Route::middleware('can:manage-subscription')->prefix('owner/promotions')->name('owner.promotions.')->group(function (): void {
        Route::get('/', [CafePromotionController::class, 'index'])->name('index');
        Route::post('/', [CafePromotionController::class, 'store'])->middleware('throttle:subscription-actions')->name('store');
        Route::get('/{promotion}', [CafePromotionController::class, 'show'])->whereNumber('promotion')->name('show');
        Route::get('/{promotion}/media/{variant?}', [CafePromotionImageController::class, 'show'])
            ->whereNumber('promotion')->whereIn('variant', ['thumbnail', 'standard'])->name('media.show');
        Route::post('/{promotion}/media', [CafePromotionImageController::class, 'store'])
            ->whereNumber('promotion')->middleware('throttle:media-uploads')->name('media.store');
        Route::delete('/{promotion}/media', [CafePromotionImageController::class, 'destroy'])
            ->whereNumber('promotion')->middleware('throttle:subscription-actions')->name('media.destroy');
        Route::patch('/{promotion}', [CafePromotionController::class, 'update'])->whereNumber('promotion')->middleware('throttle:subscription-actions')->name('update');
        Route::post('/{promotion}/schedule', [CafePromotionController::class, 'schedule'])->whereNumber('promotion')->middleware('throttle:subscription-actions')->name('schedule');
        Route::post('/{promotion}/activate', [CafePromotionController::class, 'activate'])->whereNumber('promotion')->middleware('throttle:subscription-actions')->name('activate');
        Route::post('/{promotion}/pause', [CafePromotionController::class, 'pause'])->whereNumber('promotion')->middleware('throttle:subscription-actions')->name('pause');
        Route::post('/{promotion}/resume', [CafePromotionController::class, 'resume'])->whereNumber('promotion')->middleware('throttle:subscription-actions')->name('resume');
        Route::post('/{promotion}/cancel', [CafePromotionController::class, 'cancel'])->whereNumber('promotion')->middleware('throttle:subscription-actions')->name('cancel');
    });
    Route::patch('/owner/cafe', [CafeProfileController::class, 'updateProfile'])
        ->middleware('throttle:media-uploads')
        ->name('owner.cafe.update');
    Route::post('/owner/menu', [CafeProfileController::class, 'storeMenuItem'])
        ->middleware('throttle:media-uploads')
        ->name('owner.menu.store');
    Route::post('/owner/menu/{id}/media', [MenuItemMediaController::class, 'store'])
        ->whereNumber('id')->middleware('throttle:media-uploads')->name('owner.menu.media.store');
    Route::delete('/owner/menu/{id}/media', [MenuItemMediaController::class, 'destroy'])
        ->whereNumber('id')->name('owner.menu.media.destroy');
    Route::delete('/owner/menu/{id}', [CafeProfileController::class, 'destroyMenuItem'])
        ->name('owner.menu.destroy');
    Route::post('/owner/tables', [CafeProfileController::class, 'storeTable'])
        ->name('owner.tables.store');
    Route::delete('/owner/tables/{id}', [CafeProfileController::class, 'destroyTable'])
        ->name('owner.tables.destroy');

    Route::post('/owner/schedules/shifts', [ScheduleController::class, 'storeShift'])
        ->name('owner.schedules.shifts.store');
    Route::delete('/owner/schedules/shifts/{id}', [ScheduleController::class, 'destroyShift'])
        ->name('owner.schedules.shifts.destroy');
    Route::post('/owner/schedules/shifts/{shiftId}/assignments', [ScheduleController::class, 'assignStaff'])
        ->name('owner.schedules.assignments.store');
    Route::delete('/owner/schedules/shifts/{shiftId}/assignments/{userId}', [ScheduleController::class, 'removeAssignment'])
        ->name('owner.schedules.assignments.destroy');

    Route::post('/owner/devices', [DeviceController::class, 'store'])
        ->name('owner.devices.store');
    Route::patch('/owner/devices/{id}/status', [DeviceController::class, 'updateStatus'])
        ->name('owner.devices.status');
    Route::delete('/owner/devices/{id}', [DeviceController::class, 'destroy'])
        ->name('owner.devices.destroy');

    Route::post('/visitor/reviews', [ReviewController::class, 'store'])
        ->name('visitor.reviews.store');
    Route::get('/visitor/reviews/eligible-cafes', [ReviewController::class, 'eligibleCafes'])
        ->middleware('throttle:public-cafes')->name('visitor.reviews.eligible-cafes');
    Route::get('/visitor/reviews/eligible-orders', [ReviewController::class, 'eligibleOrders'])
        ->middleware('throttle:public-cafes')->name('visitor.reviews.eligible-orders');
    Route::get('/visitor/cafes/{cafe}/order-catalog', [OrderController::class, 'catalog'])
        ->whereNumber('cafe')->middleware('throttle:public-cafes')->name('visitor.cafes.order-catalog');
    Route::get('/visitor/orders', [OrderController::class, 'index'])->name('visitor.orders.index');
    Route::post('/visitor/orders', [OrderController::class, 'store'])->name('visitor.orders.store');
    Route::get('/visitor/orders/recover/{reference}', [OrderController::class, 'recover'])->name('visitor.orders.recover');
    Route::get('/visitor/orders/{order}', [OrderController::class, 'show'])->whereNumber('order')->name('visitor.orders.show');
    Route::get('/visitor/reservations', [ReservationController::class, 'index'])->name('visitor.reservations.index');
    Route::post('/visitor/reservations', [ReservationController::class, 'store'])->name('visitor.reservations.store');
    Route::get('/visitor/reservations/recover/{reference}', [ReservationController::class, 'recover'])->name('visitor.reservations.recover');
    Route::get('/visitor/reservations/slots/{cafe}', [ReservationController::class, 'slots'])
        ->whereNumber('cafe')->name('visitor.reservations.slots');
    Route::get('/visitor/reservations/{reservation}', [ReservationController::class, 'show'])
        ->whereNumber('reservation')->name('visitor.reservations.show');
    Route::put('/owner/operating-hours/{weekday}', [OperatingHoursController::class, 'update'])
        ->whereNumber('weekday')->name('owner.operating-hours.update');
    Route::get('/cafe/reservations', [ReservationManagementController::class, 'index'])
        ->name('cafe.reservations.index');
    Route::patch('/cafe/reservations/{reservation}', [ReservationManagementController::class, 'update'])
        ->whereNumber('reservation')->name('cafe.reservations.update');
    Route::post('/visitor/reviews/{review}/replies', [ReviewController::class, 'storeReply'])
        ->name('visitor.reviews.replies.store');
    Route::post('/owner/reviews/{review}/replies', [ReviewController::class, 'storeOwnerReply'])
        ->name('owner.reviews.replies.store');
    Route::post('/visitor/reviews/{review}/helpful', [ReviewController::class, 'toggleHelpful'])
        ->name('visitor.reviews.helpful');
});

Route::middleware('auth')->group(function () {
    Route::get('/visitor/favorites/status', [FavoriteController::class, 'status'])
        ->middleware('throttle:public-cafes')->name('visitor.favorites.status');
    Route::post('/visitor/favorites/{cafe}', [FavoriteController::class, 'toggle'])
        ->name('visitor.favorites.toggle');

    Route::get('/profile', [
        ProfileController::class,
        'edit',
    ])->name('profile.edit');

    Route::patch('/profile', [
        ProfileController::class,
        'update',
    ])->name('profile.update');

    Route::delete('/profile', [
        ProfileController::class,
        'destroy',
    ])->name('profile.destroy');
});

require __DIR__.'/auth.php';

<?php

use App\Enums\UserRole;
use App\Http\Controllers\Owner\CafeProfileController;
use App\Http\Controllers\Owner\CashierStaffController;
use App\Http\Controllers\Owner\DeviceController;
use App\Http\Controllers\Owner\ScheduleController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Visitor\FavoriteController;
use App\Http\Controllers\Visitor\ReviewController;
use App\Models\User;
use App\Services\CafePageData;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Auth;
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

Route::get('/pricing', function () {
    return Inertia::render('Pricing');
})->name('pricing');

Route::middleware(['auth', 'verified'])->group(function () {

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
                    'privileges' => $cashier->pos_permissions ?? [],
                ])
                ->values()
            : [];

        $pageDataProps = [];

        if ($role === UserRole::VISITOR->value) {
            $pageDataProps = $pageData->visitor($user);
        } elseif ($role === UserRole::OWNER_CAFFE->value) {
            $pageDataProps = $pageData->owner($user);
        }

        return Inertia::render('Dashboard', [
            'role' => $role,
            'tab' => request()->query('tab', 'orders'),
            'selectedCafeSlug' => request()->query('cafe'),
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

    Route::get('/pos', function (CafePageData $pageData) {
        $user = Auth::user();

        abort_unless($user, 401);

        $role = $user->role instanceof UserRole
            ? $user->role->value
            : $user->role;

        abort_unless(in_array($role, ['owner', 'cashier'], true), 403);

        $cafe = $pageData->cafeForUser($user);
        abort_unless($cafe, 404);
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
            'posData' => $pageData->pos($user),
        ]);
    })->name('pos');

    Route::post('/owner/cashiers', [CashierStaffController::class, 'store'])
        ->name('owner.cashiers.store');
    Route::patch('/owner/cashiers/{staff_code}/shift', [CashierStaffController::class, 'updateShift'])
        ->name('owner.cashiers.shift');
    Route::delete('/owner/cashiers/{staff_code}', [CashierStaffController::class, 'destroy'])
        ->name('owner.cashiers.destroy');

    Route::patch('/owner/cafe', [CafeProfileController::class, 'updateProfile'])
        ->name('owner.cafe.update');
    Route::post('/owner/menu', [CafeProfileController::class, 'storeMenuItem'])
        ->name('owner.menu.store');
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

    Route::post('/visitor/favorites/{cafe}', [FavoriteController::class, 'toggle'])
        ->name('visitor.favorites.toggle');
    Route::post('/visitor/reviews', [ReviewController::class, 'store'])
        ->name('visitor.reviews.store');
    Route::post('/visitor/reviews/{review}/replies', [ReviewController::class, 'storeReply'])
        ->name('visitor.reviews.replies.store');
    Route::post('/owner/reviews/{review}/replies', [ReviewController::class, 'storeOwnerReply'])
        ->name('owner.reviews.replies.store');
    Route::post('/visitor/reviews/{review}/helpful', [ReviewController::class, 'toggleHelpful'])
        ->name('visitor.reviews.helpful');
});

Route::middleware('auth')->group(function () {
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

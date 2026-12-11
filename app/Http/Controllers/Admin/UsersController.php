<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class UsersController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'in:admin,owner,cashier,visitor'],
            'status' => ['nullable', 'in:active,inactive'],
            'verification' => ['nullable', 'in:verified,unverified'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ]);

        $search = trim($filters['search'] ?? '');
        $users = DB::table('users')
            ->leftJoin('cafes as cashier_cafes', 'cashier_cafes.id', '=', 'users.cafe_id')
            ->select([
                'users.id', 'users.name', 'users.email', 'users.role', 'users.email_verified_at',
                'users.deactivated_at', 'users.created_at', 'cashier_cafes.name as cashier_cafe_name',
            ])
            ->selectRaw("CASE WHEN users.role = 'visitor' AND users.email LIKE '%@deleted.invalid' THEN 1 ELSE 0 END AS is_anonymized")
            ->selectSub(DB::table('cafes as owned_cafes')->selectRaw('COUNT(*)')
                ->whereColumn('owned_cafes.owner_id', 'users.id'), 'owned_cafe_count')
            ->selectSub(DB::table('orders')->selectRaw('COUNT(*)')
                ->whereColumn('orders.user_id', 'users.id'), 'order_count')
            ->selectSub(DB::table('reservations')->selectRaw('COUNT(*)')
                ->whereColumn('reservations.user_id', 'users.id'), 'reservation_count')
            ->selectSub(DB::table('reviews')->selectRaw('COUNT(*)')
                ->whereColumn('reviews.user_id', 'users.id'), 'review_count')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(function (Builder $query) use ($term): void {
                    $query->where('users.name', 'like', $term)
                        ->orWhere(function (Builder $query) use ($term): void {
                            $query->where('users.role', '<>', 'visitor')->where('users.email', 'like', $term);
                        })
                        ->orWhere(function (Builder $query) use ($term): void {
                            $query->where('users.role', 'visitor')
                                ->where('users.email', 'not like', '%@deleted.invalid')
                                ->where('users.email', 'like', $term);
                        });
                });
            })
            ->when($filters['role'] ?? null, fn (Builder $query, string $role) => $query->where('users.role', $role))
            ->when($filters['status'] ?? null, function (Builder $query, string $status): void {
                $status === 'active'
                    ? $query->whereNull('users.deactivated_at')
                    : $query->whereNotNull('users.deactivated_at');
            })
            ->when($filters['verification'] ?? null, function (Builder $query, string $verification): void {
                $verification === 'verified'
                    ? $query->whereNotNull('users.email_verified_at')
                    : $query->whereNull('users.email_verified_at');
            })
            ->orderByDesc('users.created_at')->orderByDesc('users.id')
            ->paginate(20, ['*'], 'page', (int) ($filters['page'] ?? 1))
            ->withQueryString();

        $users->through(fn (object $user): array => [
            'id' => (int) $user->id,
            'name' => $user->is_anonymized ? 'Pengunjung Anonim' : $user->name,
            'email' => $user->is_anonymized ? null : $user->email,
            'isAnonymized' => (bool) $user->is_anonymized,
            'role' => $user->role,
            'isActive' => $user->deactivated_at === null,
            'canAdminister' => (int) $user->id !== (int) $request->user()->id && ! (bool) $user->is_anonymized,
            'isVerified' => $user->email_verified_at !== null,
            'createdAt' => $user->created_at,
            'relationship' => match ($user->role) {
                'owner' => (int) $user->owned_cafe_count.' gerai dikelola',
                'cashier' => $user->cashier_cafe_name ?? 'Belum terhubung ke gerai',
                'visitor' => $user->is_anonymized ? 'Akun telah dianonimkan' : 'Pengunjung CafeFinder',
                default => 'Pengelola platform',
            },
            'activity' => [
                'orders' => (int) $user->order_count,
                'reservations' => (int) $user->reservation_count,
                'reviews' => (int) $user->review_count,
            ],
        ]);

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'filters' => [
                'search' => $search,
                'role' => $filters['role'] ?? '',
                'status' => $filters['status'] ?? '',
                'verification' => $filters['verification'] ?? '',
            ],
        ]);
    }

    public function show(Request $request, int $user): Response
    {
        $account = DB::table('users')
            ->leftJoin('cafes as cashier_cafes', 'cashier_cafes.id', '=', 'users.cafe_id')
            ->where('users.id', $user)
            ->select([
                'users.id', 'users.name', 'users.email', 'users.role', 'users.email_verified_at',
                'users.deactivated_at', 'users.created_at', 'users.updated_at', 'cashier_cafes.id as cashier_cafe_id',
                'cashier_cafes.name as cashier_cafe_name', 'cashier_cafes.archived_at as cashier_cafe_archived_at',
            ])
            ->selectRaw("CASE WHEN users.role = 'visitor' AND users.email LIKE '%@deleted.invalid' THEN 1 ELSE 0 END AS is_anonymized")
            ->first();

        abort_unless($account, 404);

        $anonymized = (bool) $account->is_anonymized;
        $activity = [
            'orders' => (int) DB::table('orders')->where('user_id', $account->id)->count(),
            'reservations' => (int) DB::table('reservations')->where('user_id', $account->id)->count(),
            'reviews' => (int) DB::table('reviews')->where('user_id', $account->id)->count(),
        ];
        $recentActivity = collect()
            ->merge(DB::table('orders')->where('user_id', $account->id)->latest('created_at')->limit(5)
                ->get(['status', 'created_at'])->map(fn (object $row): array => ['type' => 'Order', 'status' => $row->status, 'at' => $row->created_at]))
            ->merge(DB::table('reservations')->where('user_id', $account->id)->latest('created_at')->limit(5)
                ->get(['status', 'created_at'])->map(fn (object $row): array => ['type' => 'Reservasi', 'status' => $row->status, 'at' => $row->created_at]))
            ->merge(DB::table('reviews')->where('user_id', $account->id)->latest('created_at')->limit(5)
                ->get(['moderation_pending_at', 'created_at'])->map(fn (object $row): array => [
                    'type' => 'Ulasan',
                    'status' => $row->moderation_pending_at === null ? 'Tersedia' : 'Menunggu moderasi',
                    'at' => $row->created_at,
                ]))
            ->sortByDesc('at')->take(8)->values();

        $relationship = match ($account->role) {
            'owner' => DB::table('cafes')->where('owner_id', $account->id)
                ->orderBy('name')->get(['id', 'name', 'area', 'is_open', 'archived_at'])
                ->map(fn (object $cafe): array => [
                    'id' => (int) $cafe->id, 'name' => $cafe->name, 'area' => $cafe->area,
                    'isOpen' => (bool) $cafe->is_open, 'isArchived' => $cafe->archived_at !== null,
                ])->all(),
            'cashier' => $account->cashier_cafe_id === null ? null : [
                'id' => (int) $account->cashier_cafe_id,
                'name' => $account->cashier_cafe_name,
                'isArchived' => $account->cashier_cafe_archived_at !== null,
            ],
            'visitor' => ['anonymized' => $anonymized],
            default => null,
        };

        return Inertia::render('Admin/Users/Show', [
            'user' => [
                'id' => (int) $account->id,
                'name' => $anonymized ? 'Pengunjung Anonim' : $account->name,
                'email' => $anonymized ? null : $account->email,
                'isAnonymized' => $anonymized,
                'role' => $account->role,
                'isActive' => $account->deactivated_at === null,
                'canAdminister' => (int) $account->id !== (int) $request->user()->id && ! $anonymized,
                'deactivatedAt' => $account->deactivated_at,
                'isVerified' => $account->email_verified_at !== null,
                'createdAt' => $account->created_at,
                'updatedAt' => $account->updated_at,
            ],
            'relationship' => $relationship,
            'activity' => $activity,
            'recentActivity' => $recentActivity,
        ]);
    }
}

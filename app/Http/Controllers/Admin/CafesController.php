<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class CafesController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,archived,suspended,pending'],
            'operation' => ['nullable', 'in:open,closed'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ]);

        $search = trim($filters['search'] ?? '');
        $cafes = $this->cafeListing()
            ->when($search !== '', fn (Builder $query) => $query->where('cafes.name', 'like', '%'.$search.'%'))
            ->when($filters['status'] ?? null, function (Builder $query, string $status): void {
                match ($status) {
                    'archived' => $query->whereNotNull('cafes.archived_at'),
                    'suspended' => $query->whereNull('cafes.archived_at')->whereNotNull('cafes.suspended_at'),
                    'pending' => $query->where('cafes.verification_status', 'pending'),
                    default => $query->whereNull('cafes.archived_at')->whereNull('cafes.suspended_at')
                        ->where('cafes.verification_status', 'approved'),
                };
            })
            ->when($filters['operation'] ?? null, fn (Builder $query, string $operation) => $query->where('cafes.is_open', $operation === 'open'))
            ->orderByDesc('cafes.created_at')->orderByDesc('cafes.id')
            ->paginate(20, ['*'], 'page', (int) ($filters['page'] ?? 1))
            ->withQueryString();

        $cafes->through(fn (object $cafe): array => $this->presentCafe($cafe));

        return Inertia::render('Admin/Cafes/Index', [
            'cafes' => $cafes,
            'filters' => [
                'search' => $search,
                'status' => $filters['status'] ?? '',
                'operation' => $filters['operation'] ?? '',
            ],
        ]);
    }

    public function show(int $cafe): Response
    {
        $record = $this->cafeListing()->where('cafes.id', $cafe)->first();
        abort_unless($record, 404);

        $activity = DB::table('orders')->where('cafe_id', $cafe)
            ->selectRaw("'order' as type, status, created_at as occurred_at")
            ->unionAll(DB::table('reservations')->where('cafe_id', $cafe)
                ->selectRaw("'reservation' as type, status, created_at as occurred_at"))
            ->unionAll(DB::table('pos_sessions')->where('cafe_id', $cafe)
                ->selectRaw("'shift' as type, status, created_at as occurred_at"))
            ->orderByDesc('occurred_at')->limit(10)->get()
            ->map(fn (object $event): array => [
                'type' => match ($event->type) {
                    'order' => 'Order', 'reservation' => 'Reservasi', default => 'Shift POS',
                },
                'status' => $event->status,
                'at' => $event->occurred_at,
            ])->all();

        $owner = $record->owner_id === null ? null : [
            'id' => (int) $record->owner_id,
            'name' => $record->owner_name,
            'email' => $record->owner_email,
            'isActive' => $record->owner_deactivated_at === null,
            'isVerified' => $record->owner_email_verified_at !== null,
        ];

        return Inertia::render('Admin/Cafes/Show', [
            'cafe' => [...$this->presentCafe($record),
                'slug' => $record->slug,
                'address' => $record->address,
                'createdAt' => $record->created_at,
                'updatedAt' => $record->updated_at,
            ],
            'owner' => $owner,
            'activity' => $activity,
        ]);
    }

    private function cafeListing(): Builder
    {
        return DB::table('cafes')
            ->leftJoin('users as owners', 'owners.id', '=', 'cafes.owner_id')
            ->select([
                'cafes.id', 'cafes.name', 'cafes.slug', 'cafes.area', 'cafes.address', 'cafes.is_open',
                'cafes.archived_at', 'cafes.suspended_at', 'cafes.verification_status', 'cafes.created_at', 'cafes.updated_at', 'cafes.owner_id',
                'owners.name as owner_name', 'owners.email as owner_email', 'owners.deactivated_at as owner_deactivated_at',
                'owners.email_verified_at as owner_email_verified_at',
            ])
            ->selectSub(DB::table('menu_items')->selectRaw('COUNT(*)')
                ->whereColumn('menu_items.cafe_id', 'cafes.id')->whereNull('menu_items.archived_at'), 'menu_count')
            ->selectSub(DB::table('users as cashiers')->selectRaw('COUNT(*)')
                ->whereColumn('cashiers.cafe_id', 'cafes.id')->where('cashiers.role', 'cashier'), 'cashier_count')
            ->selectSub(DB::table('orders')->selectRaw('COUNT(*)')
                ->whereColumn('orders.cafe_id', 'cafes.id'), 'order_count')
            ->selectSub(DB::table('orders')->selectRaw('COUNT(*)')
                ->whereColumn('orders.cafe_id', 'cafes.id')->where('orders.status', '<>', 'held')
                ->where(fn (Builder $query) => $query->whereNotNull('orders.cashier_id')->orWhereNotNull('orders.pos_session_id')),
                'pos_transaction_count')
            ->selectSub(DB::table('reservations')->selectRaw('COUNT(*)')
                ->whereColumn('reservations.cafe_id', 'cafes.id'), 'reservation_count');
    }

    /** @return array<string, mixed> */
    private function presentCafe(object $cafe): array
    {
        return [
            'id' => (int) $cafe->id,
            'name' => $cafe->name,
            'area' => $cafe->area,
            'isOpen' => (bool) $cafe->is_open,
            'isArchived' => $cafe->archived_at !== null,
            'isSuspended' => $cafe->suspended_at !== null,
            'suspendedAt' => $cafe->suspended_at,
            'verificationStatus' => $cafe->verification_status,
            'archivedAt' => $cafe->archived_at,
            'createdAt' => $cafe->created_at,
            'owner' => $cafe->owner_name,
            'ownerIsActive' => $cafe->owner_deactivated_at === null && $cafe->owner_id !== null,
            'counts' => [
                'menus' => (int) $cafe->menu_count,
                'cashiers' => (int) $cafe->cashier_count,
                'orders' => (int) $cafe->order_count,
                'posTransactions' => (int) $cafe->pos_transaction_count,
                'reservations' => (int) $cafe->reservation_count,
            ],
        ];
    }
}

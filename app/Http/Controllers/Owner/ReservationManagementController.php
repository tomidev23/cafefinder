<?php

namespace App\Http\Controllers\Owner;

use App\Enums\PosPermission;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReservationManagementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        [, $cafe] = $this->context($request);
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'status' => ['nullable', 'in:pending,confirmed,rejected,cancelled,completed'],
        ]);

        $records = DB::table('reservations')->useWritePdo()->where('cafe_id', $cafe->id)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->orderByDesc('reservation_date')->orderByDesc('id')
            ->paginate(15, ['id', 'booking_code', 'table_id', 'reservation_date', 'time_slot',
                'guests', 'area', 'status']);

        return response()->json($records)->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, int $reservation): JsonResponse
    {
        [$actor, $cafe] = $this->context($request);
        $data = $request->validate(['status' => ['required', 'in:confirmed,rejected,completed']]);

        $record = DB::transaction(function () use ($actor, $cafe, $reservation, $data): object {
            if ($actor->role === UserRole::CASHIER->value) {
                $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
                abort_if($actor->deactivated_at !== null, 403);
            }

            $lockedCafe = Cafe::query()->lockForUpdate()->findOrFail($cafe->id);
            abort_if($lockedCafe->archived_at !== null, 422, 'Gerai arsip tidak dapat memproses reservasi.');
            $this->authorizeActor($actor, $lockedCafe);
            $current = DB::table('reservations')->where('cafe_id', $lockedCafe->id)
                ->lockForUpdate()->find($reservation);
            abort_unless($current, 404);
            $canTransition = ($current->status === 'pending' && in_array($data['status'], ['confirmed', 'rejected'], true))
                || ($current->status === 'confirmed' && $data['status'] === 'completed'
                    && Carbon::parse($current->reservation_date.' '.substr($current->time_slot, 6))->isPast());
            abort_unless($canTransition || $current->status === $data['status'], 409,
                'Status reservasi atau waktu penyelesaian tidak valid.');

            if ($canTransition) {
                DB::table('reservations')->where('id', $current->id)->update([
                    'status' => $data['status'], 'updated_at' => now(),
                ]);
            }

            return DB::table('reservations')->find($current->id);
        }, attempts: 3);

        return response()->json(['reservation' => [
            'id' => (int) $record->id,
            'code' => $record->booking_code,
            'status' => $record->status,
        ]])->header('Cache-Control', 'no-store, private');
    }

    /** @return array{User, Cafe} */
    private function context(Request $request): array
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->deactivated_at === null, 403);
        $cafe = match ($actor->role) {
            UserRole::OWNER_CAFFE->value => $actor->ownedCafe,
            UserRole::CASHIER->value => $actor->cafe,
            default => null,
        };
        abort_unless($cafe instanceof Cafe, 403);
        $this->authorizeActor($actor, $cafe);

        return [$actor, $cafe];
    }

    private function authorizeActor(User $actor, Cafe $cafe): void
    {
        if ($actor->role === UserRole::OWNER_CAFFE->value) {
            abort_unless((int) $cafe->owner_id === (int) $actor->id && $actor->hasVerifiedEmail(), 403);

            return;
        }

        Gate::forUser($actor)->authorize('usePosPermission', [$cafe, PosPermission::RESERVATIONS->value]);
    }
}

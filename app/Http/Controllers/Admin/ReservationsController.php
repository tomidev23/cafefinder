<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\MonitoringPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ReservationsController extends Controller
{
    public function index(Request $request, MonitoringPeriod $period): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'cafe_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:pending,confirmed,rejected,cancelled,completed'],
            'period' => ['sometimes', 'in:today,7d,30d,month,custom'],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ]);

        $range = $period->resolve($filters);
        $query = DB::table('reservations')->join('cafes', 'cafes.id', '=', 'reservations.cafe_id')
            ->leftJoin('cafe_tables', 'cafe_tables.id', '=', 'reservations.table_id')
            ->leftJoin('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
            ->whereBetween('reservations.reservation_date', [$range['from'], $range['to']])
            ->when(isset($filters['cafe_id']), fn (Builder $query) => $query->where('reservations.cafe_id', (int) $filters['cafe_id']))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('reservations.status', $status))
            ->when(trim($filters['search'] ?? '') !== '', fn (Builder $query) => $query->where('reservations.booking_code', 'like', '%'.trim($filters['search']).'%'))
            ->select([
                'reservations.id', 'reservations.cafe_id', 'cafes.name as cafe_name', 'reservations.booking_code',
                'reservations.reservation_date', 'reservations.time_slot', 'reservations.guests', 'reservations.status',
                'reservations.table_id', 'cafe_tables.table_number', 'cafe_tables.capacity', 'table_zones.name as zone_name',
                'reservations.created_at',
            ])->orderByDesc('reservations.reservation_date')->orderBy('reservations.time_slot')->orderByDesc('reservations.id');

        $summary = DB::table('reservations')
            ->whereBetween('reservation_date', [$range['from'], $range['to']])
            ->when(isset($filters['cafe_id']), fn (Builder $query) => $query->where('cafe_id', (int) $filters['cafe_id']))
            ->selectRaw("COUNT(*) as total, SUM(guests) as guests,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) as confirmed,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected,
                SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled")
            ->first();

        $reservations = $query->paginate(20, ['*'], 'page', (int) ($filters['page'] ?? 1))->withQueryString();
        $reservations->through(fn (object $reservation): array => [
            'id' => (int) $reservation->id,
            'bookingCode' => $reservation->booking_code,
            'cafe' => $reservation->cafe_name,
            'date' => $reservation->reservation_date,
            'timeSlot' => $reservation->time_slot,
            'guests' => (int) $reservation->guests,
            'status' => $reservation->status,
            'table' => $reservation->table_number === null ? null : [
                'number' => $reservation->table_number,
                'capacity' => $reservation->capacity === null ? null : (int) $reservation->capacity,
                'zone' => $reservation->zone_name,
            ],
            'createdAt' => $reservation->created_at,
        ]);

        return Inertia::render('Admin/Reservations/Index', [
            'reservations' => $reservations,
            'cafes' => DB::table('cafes')->orderBy('name')->get(['id', 'name']),
            'filters' => [
                ...$filters,
                'search' => trim($filters['search'] ?? ''),
                'cafe_id' => $filters['cafe_id'] ?? '',
                'status' => $filters['status'] ?? '',
                'period' => $filters['period'] ?? '30d',
                'from' => $range['from'],
                'to' => $range['to'],
            ],
            'summary' => collect((array) $summary)->map(fn (mixed $value): int => (int) $value)->all(),
        ]);
    }

    public function show(int $reservation): Response
    {
        $record = DB::table('reservations')->join('cafes', 'cafes.id', '=', 'reservations.cafe_id')
            ->leftJoin('cafe_tables', 'cafe_tables.id', '=', 'reservations.table_id')
            ->leftJoin('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
            ->where('reservations.id', $reservation)
            ->first([
                'reservations.id', 'cafes.id as cafe_id', 'cafes.name as cafe_name', 'reservations.booking_code',
                'reservations.reservation_date', 'reservations.time_slot', 'reservations.guests', 'reservations.status',
                'reservations.table_id', 'cafe_tables.table_number', 'cafe_tables.capacity', 'table_zones.name as zone_name',
                'reservations.created_at', 'reservations.updated_at',
            ]);
        abort_unless($record, 404);

        return Inertia::render('Admin/Reservations/Show', [
            'reservation' => [
                'id' => (int) $record->id,
                'bookingCode' => $record->booking_code,
                'cafe' => ['id' => (int) $record->cafe_id, 'name' => $record->cafe_name],
                'date' => $record->reservation_date,
                'timeSlot' => $record->time_slot,
                'guests' => (int) $record->guests,
                'status' => $record->status,
                'table' => $record->table_number === null ? null : [
                    'number' => $record->table_number,
                    'capacity' => $record->capacity === null ? null : (int) $record->capacity,
                    'zone' => $record->zone_name,
                ],
                'createdAt' => $record->created_at,
                'updatedAt' => $record->updated_at,
            ],
        ]);
    }
}

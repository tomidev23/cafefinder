<?php

namespace App\Http\Controllers\Visitor;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\VisitorReservationRequest;
use App\Models\Cafe;
use App\Models\User;
use App\Services\VisitorReservations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReservationController extends Controller
{
    public function store(VisitorReservationRequest $request, VisitorReservations $reservations): JsonResponse
    {
        $visitor = $request->user();
        abort_unless($visitor instanceof User, 401);
        $result = $reservations->reserve($visitor, $request->validated());

        return response()->json($result, $result['replayed'] ? 200 : 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function index(Request $request): JsonResponse
    {
        $visitor = $this->visitor($request);
        $request->validate(['page' => ['sometimes', 'integer', 'between:1,100000']]);
        $records = DB::table('reservations')->useWritePdo()->where('reservations.user_id', $visitor->id)
            ->leftJoin('cafes', 'cafes.id', '=', 'reservations.cafe_id')
            ->orderByDesc('reservations.reservation_date')->orderByDesc('reservations.id')
            ->paginate(15, ['reservations.id', 'reservations.cafe_id', 'reservations.table_id',
                'reservations.booking_code', 'reservations.reservation_date', 'reservations.time_slot',
                'reservations.guests', 'reservations.area', 'reservations.status', 'cafes.name as cafe_name']);

        return response()->json($records)->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, int $reservation): JsonResponse
    {
        $visitor = $this->visitor($request);
        $record = DB::table('reservations')->useWritePdo()->where('user_id', $visitor->id)
            ->select(['id', 'cafe_id', 'table_id', 'booking_code', 'reservation_date',
                'time_slot', 'guests', 'area', 'notes', 'status'])->find($reservation);
        abort_unless($record, 404);

        return response()->json(['reservation' => $record])->header('Cache-Control', 'no-store, private');
    }

    public function recover(Request $request, string $reference, VisitorReservations $reservations): JsonResponse
    {
        $visitor = $this->visitor($request);
        $data = $request->validate(['cafe_id' => ['required', 'integer', 'min:1']]);
        abort_unless(preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $reference) === 1, 404);
        $code = $reservations->codeFor($visitor, (int) $data['cafe_id'], $reference);
        $record = DB::table('reservations')->useWritePdo()->where('user_id', $visitor->id)
            ->where('cafe_id', $data['cafe_id'])->where('booking_code', $code)
            ->first(['id', 'booking_code', 'cafe_id', 'table_id', 'reservation_date',
                'time_slot', 'guests', 'area', 'status']);
        abort_unless($record, 404);

        return response()->json(['reservation' => [
            'id' => (int) $record->id,
            'code' => $record->booking_code,
            'cafeId' => (int) $record->cafe_id,
            'tableId' => (int) $record->table_id,
            'date' => $record->reservation_date,
            'timeSlot' => $record->time_slot,
            'guests' => (int) $record->guests,
            'area' => $record->area,
            'status' => $record->status,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function slots(Request $request, Cafe $cafe): JsonResponse
    {
        $this->visitor($request);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today']]);
        abort_unless($cafe->canReceiveNewOperations(), 404);

        $weekday = Carbon::createFromFormat('Y-m-d', $data['date'])->dayOfWeek;
        $hours = DB::table('cafe_operating_hours')->where('cafe_id', $cafe->id)
            ->where('weekday', $weekday)->first(['opens_at', 'closes_at']);
        if ($hours === null) {
            return response()->json(['slots' => []])->header('Cache-Control', 'no-store, private');
        }

        $tables = DB::table('cafe_tables')->join('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
            ->where('table_zones.cafe_id', $cafe->id)->where('cafe_tables.status', 'available')
            ->orderBy('cafe_tables.id')
            ->get(['cafe_tables.id', 'cafe_tables.table_number', 'cafe_tables.capacity', 'table_zones.name as area']);
        $occupied = DB::table('reservations')->where('cafe_id', $cafe->id)
            ->where('reservation_date', $data['date'])->whereIn('status', ['pending', 'confirmed'])
            ->get(['table_id', 'time_slot']);

        $open = ((int) substr($hours->opens_at, 0, 2)) * 60 + (int) substr($hours->opens_at, 3, 2);
        $close = ((int) substr($hours->closes_at, 0, 2)) * 60 + (int) substr($hours->closes_at, 3, 2);
        $slots = [];
        for ($start = $open; $start + 120 <= $close; $start += 120) {
            $label = sprintf('%02d:%02d-%02d:%02d', intdiv($start, 60), $start % 60,
                intdiv($start + 120, 60), ($start + 120) % 60);
            if (! Carbon::parse($data['date'].' '.substr($label, 0, 5))->isFuture()) {
                continue;
            }

            $slots[] = [
                'time' => $label,
                'tables' => $tables->filter(fn (object $table): bool => ! $occupied->contains(
                    fn (object $booking): bool => (int) $booking->table_id === (int) $table->id && $booking->time_slot === $label,
                ))->map(fn (object $table): array => [
                    'id' => (int) $table->id,
                    'name' => 'Meja #'.$table->table_number,
                    'capacity' => (int) $table->capacity,
                    'area' => $table->area,
                ])->values()->all(),
            ];
        }

        return response()->json(['slots' => $slots])->header('Cache-Control', 'no-store, private');
    }

    private function visitor(Request $request): User
    {
        $visitor = $request->user();
        abort_unless($visitor instanceof User && $visitor->role === UserRole::VISITOR->value
            && $visitor->deactivated_at === null && $visitor->hasVerifiedEmail(), 403);

        return $visitor;
    }
}

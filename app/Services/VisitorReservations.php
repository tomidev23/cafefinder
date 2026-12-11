<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Cafe;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VisitorReservations
{
    /**
     * @param  array<string, mixed>  $data
     * @return array{reservation: array<string, mixed>, replayed: bool}
     */
    public function reserve(User $visitor, array $data): array
    {
        $code = $this->codeFor($visitor, (int) $data['cafe_id'], $data['idempotency_key']);

        try {
            return DB::transaction(function () use ($visitor, $data, $code): array {
                $account = User::query()->lockForUpdate()->findOrFail($visitor->id);
                abort_unless($account->role === UserRole::VISITOR->value
                    && $account->deactivated_at === null && $account->hasVerifiedEmail(), 403);

                $cafe = Cafe::query()->lockForUpdate()->find($data['cafe_id']);
                abort_unless($cafe, 404);

                $existing = DB::table('reservations')->where('booking_code', $code)
                    ->where('user_id', $account->id)->first();
                if ($existing !== null) {
                    abort_if((int) $existing->table_id !== (int) $data['table_id']
                        || $existing->reservation_date !== $data['reservation_date']
                        || $existing->time_slot !== $data['time_slot']
                        || (int) $existing->guests !== (int) $data['guests']
                        || $existing->notes !== ($data['notes'] ?? null), 409,
                        'Referensi reservasi sudah digunakan untuk isi yang berbeda.');

                    return ['reservation' => $this->summary($existing), 'replayed' => true];
                }

                abort_unless($cafe->canReceiveNewOperations(), 422,
                    'Gerai tidak menerima reservasi saat ini.');

                $table = DB::table('cafe_tables')
                    ->join('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
                    ->where('cafe_tables.id', $data['table_id'])
                    ->where('table_zones.cafe_id', $cafe->id)
                    ->where('cafe_tables.status', 'available')
                    ->lockForUpdate()
                    ->first(['cafe_tables.id', 'cafe_tables.capacity', 'table_zones.name as area']);
                if ($table === null || (int) $data['guests'] > (int) $table->capacity) {
                    throw ValidationException::withMessages(['table_id' => 'Meja tidak tersedia atau kapasitasnya tidak mencukupi.']);
                }

                $date = Carbon::createFromFormat('Y-m-d', $data['reservation_date'])->startOfDay();
                $hours = DB::table('cafe_operating_hours')->where('cafe_id', $cafe->id)
                    ->where('weekday', $date->dayOfWeek)->first(['opens_at', 'closes_at']);
                if ($hours === null || ! $this->validSlot($data['time_slot'], $hours->opens_at, $hours->closes_at)
                    || ! Carbon::parse($data['reservation_date'].' '.substr($data['time_slot'], 0, 5))->isFuture()) {
                    throw ValidationException::withMessages(['time_slot' => 'Pilih slot dua jam yang tersedia dalam jam operasional gerai.']);
                }

                $occupied = DB::table('reservations')->where('cafe_id', $cafe->id)
                    ->where('table_id', $table->id)
                    ->where('reservation_date', $data['reservation_date'])
                    ->where('time_slot', $data['time_slot'])
                    ->whereIn('status', ['pending', 'confirmed'])
                    ->exists();
                if ($occupied) {
                    throw ValidationException::withMessages(['table_id' => 'Meja sudah dipesan pada slot ini.']);
                }

                $now = now();
                $id = DB::table('reservations')->insertGetId([
                    'cafe_id' => $cafe->id,
                    'user_id' => $account->id,
                    'table_id' => $table->id,
                    'booking_code' => $code,
                    'reservation_date' => $data['reservation_date'],
                    'time_slot' => $data['time_slot'],
                    'guests' => (int) $data['guests'],
                    'area' => $table->area,
                    'notes' => $data['notes'] ?? null,
                    'status' => 'pending',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return ['reservation' => $this->summary(DB::table('reservations')->find($id)), 'replayed' => false];
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = DB::table('reservations')->where('booking_code', $code)->where('user_id', $visitor->id)->first();
            if ($existing === null) {
                throw $exception;
            }

            return $this->reserve($visitor, $data);
        }
    }

    public function codeFor(User $visitor, int $cafeId, string $reference): string
    {
        return 'RES-'.strtoupper(substr(hash_hmac('sha256',
            $visitor->id.':'.$cafeId.':'.$reference, config('app.key')), 0, 24));
    }

    public function validSlot(string $slot, string $opening, string $closing): bool
    {
        [$start, $end] = explode('-', $slot, 2);
        $startMinute = $this->minutes($start);
        $endMinute = $this->minutes($end);
        $openMinute = $this->minutes(substr($opening, 0, 5));
        $closeMinute = $this->minutes(substr($closing, 0, 5));

        return $endMinute - $startMinute === 120
            && $startMinute >= $openMinute
            && $endMinute <= $closeMinute
            && ($startMinute - $openMinute) % 120 === 0;
    }

    private function minutes(string $time): int
    {
        [$hour, $minute] = explode(':', $time, 2);

        return (int) $hour * 60 + (int) $minute;
    }

    /** @return array<string, mixed> */
    private function summary(object $reservation): array
    {
        return [
            'id' => (int) $reservation->id,
            'code' => $reservation->booking_code,
            'cafeId' => (int) $reservation->cafe_id,
            'tableId' => (int) $reservation->table_id,
            'date' => $reservation->reservation_date,
            'timeSlot' => $reservation->time_slot,
            'guests' => (int) $reservation->guests,
            'area' => $reservation->area,
            'status' => $reservation->status,
        ];
    }
}

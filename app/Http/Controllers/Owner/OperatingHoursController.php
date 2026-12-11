<?php

namespace App\Http\Controllers\Owner;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OperatingHoursController extends Controller
{
    public function update(Request $request, int $weekday): RedirectResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User && $owner->role === UserRole::OWNER_CAFFE->value, 403);
        abort_unless($weekday >= 0 && $weekday <= 6, 404);

        $data = $request->validate([
            'closed' => ['required', 'boolean'],
            'opens_at' => ['required_if:closed,false', 'nullable', 'date_format:H:i'],
            'closes_at' => ['required_if:closed,false', 'nullable', 'date_format:H:i'],
        ]);

        $closed = (bool) $data['closed'];
        $open = $closed ? null : $data['opens_at'];
        $close = $closed ? null : $data['closes_at'];
        if (! $closed && (strtotime($close) - strtotime($open) < 7200)) {
            throw ValidationException::withMessages(['closes_at' => 'Jam tutup harus setidaknya dua jam setelah jam buka pada hari yang sama.']);
        }

        DB::transaction(function () use ($owner, $weekday, $closed, $open, $close): void {
            $cafe = Cafe::query()->where('owner_id', $owner->id)->lockForUpdate()->firstOrFail();
            $active = DB::table('reservations')->where('cafe_id', $cafe->id)
                ->whereDate('reservation_date', '>=', today())
                ->whereIn('status', ['pending', 'confirmed'])
                ->get(['reservation_date', 'time_slot']);

            foreach ($active as $reservation) {
                if (Carbon::parse($reservation->reservation_date)->dayOfWeek !== $weekday) {
                    continue;
                }

                [$slotOpen, $slotClose] = explode('-', $reservation->time_slot, 2);
                if ($closed || $slotOpen < $open || $slotClose > $close) {
                    throw ValidationException::withMessages(['opens_at' => 'Jam operasional baru bertentangan dengan reservasi yang belum selesai.']);
                }
            }

            if ($closed) {
                DB::table('cafe_operating_hours')->where('cafe_id', $cafe->id)->where('weekday', $weekday)->delete();

                return;
            }

            DB::table('cafe_operating_hours')->updateOrInsert(
                ['cafe_id' => $cafe->id, 'weekday' => $weekday],
                ['opens_at' => $open, 'closes_at' => $close, 'updated_at' => now(), 'created_at' => now()],
            );
        }, attempts: 3);

        return back()->with('status', 'Jam operasional berhasil diperbarui.');
    }
}

<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ScheduleController extends Controller
{
    /**
     * Store a new work shift for the owner's cafe.
     */
    public function storeShift(Request $request): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);
        $cafe = $this->resolveOwnerCafe($owner);

        abort_unless($cafe, 422, 'Silakan lengkapi profil kafe terlebih dahulu.');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'status' => ['nullable', 'in:scheduled,active,completed,cancelled'],
        ]);

        $now = now();

        DB::table('work_shifts')->insert([
            'cafe_id' => $cafe->id,
            'name' => $validated['name'],
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'],
            'status' => $validated['status'] ?? 'scheduled',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return back()->with('status', "Shift {$validated['name']} berhasil ditambahkan.");
    }

    /**
     * Delete a work shift belonging to the owner's cafe.
     */
    public function destroyShift(Request $request, int $id): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);
        $cafe = $this->resolveOwnerCafe($owner);

        abort_unless($cafe, 404);

        $deleted = DB::table('work_shifts')
            ->where('id', $id)
            ->where('cafe_id', $cafe->id)
            ->delete();

        abort_unless($deleted > 0, 404);

        return back()->with('status', 'Shift berhasil dihapus.');
    }

    /**
     * Assign or update a staff member on a work shift.
     */
    public function assignStaff(Request $request, int $shiftId): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);
        $cafe = $this->resolveOwnerCafe($owner);

        abort_unless($cafe, 404);

        $shift = DB::table('work_shifts')
            ->where('id', $shiftId)
            ->where('cafe_id', $cafe->id)
            ->first(['id', 'name']);

        abort_unless($shift, 404);

        $validated = $request->validate([
            'user_id' => ['required', 'integer'],
            'position' => ['required', 'string', 'max:80'],
            'attendance_status' => ['nullable', 'in:scheduled,present,absent,completed'],
        ]);

        $staff = User::query()
            ->where('id', $validated['user_id'])
            ->where('role', 'cashier')
            ->where('cafe_id', $cafe->id)
            ->first(['id', 'name']);

        abort_unless($staff, 404);

        $now = now();
        $existingAssignment = DB::table('shift_assignments')
            ->where('shift_id', $shift->id)
            ->where('user_id', $staff->id)
            ->first(['id']);

        if ($existingAssignment) {
            DB::table('shift_assignments')
                ->where('id', $existingAssignment->id)
                ->update([
                    'position' => $validated['position'],
                    'attendance_status' => $validated['attendance_status'] ?? 'scheduled',
                    'updated_at' => $now,
                ]);
        } else {
            DB::table('shift_assignments')->insert([
                'shift_id' => $shift->id,
                'user_id' => $staff->id,
                'position' => $validated['position'],
                'attendance_status' => $validated['attendance_status'] ?? 'scheduled',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return back()->with('status', "{$staff->name} ditugaskan ke {$shift->name}.");
    }

    /**
     * Remove a staff assignment from a work shift.
     */
    public function removeAssignment(Request $request, int $shiftId, int $userId): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);
        $cafe = $this->resolveOwnerCafe($owner);

        abort_unless($cafe, 404);

        $shiftExists = DB::table('work_shifts')
            ->where('id', $shiftId)
            ->where('cafe_id', $cafe->id)
            ->exists();

        abort_unless($shiftExists, 404);

        $deleted = DB::table('shift_assignments')
            ->where('shift_id', $shiftId)
            ->where('user_id', $userId)
            ->delete();

        abort_unless($deleted > 0, 404);

        return back()->with('status', 'Penugasan staf berhasil dihapus.');
    }

    private function authorizeOwner(Request $request): User
    {
        $owner = $request->user();

        abort_unless($owner && $owner->role === 'owner', 403);

        return $owner;
    }

    private function resolveOwnerCafe(User $owner): ?Cafe
    {
        return $owner->ownedCafe()->first();
    }
}

<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeviceController extends Controller
{
    /**
     * Store a new hardware device for the owner's cafe.
     */
    public function store(Request $request): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);
        $cafe = $this->resolveOwnerCafe($owner);

        abort_unless($cafe, 422, 'Silakan lengkapi profil kafe terlebih dahulu.');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'device_type' => ['required', 'in:printer,tablet,speaker,bluetooth,other'],
            'serial_number' => ['nullable', 'string', 'max:120'],
            'connectivity' => ['nullable', 'string', 'max:80'],
            'status' => ['nullable', 'in:online,offline,connected,active,ready'],
        ]);

        $now = now();

        DB::table('devices')->insert([
            'cafe_id' => $cafe->id,
            'name' => $validated['name'],
            'device_type' => $validated['device_type'],
            'serial_number' => $validated['serial_number'] ?: null,
            'connectivity' => $validated['connectivity'] ?: null,
            'status' => $validated['status'] ?? 'online',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return back()->with('status', "Perangkat {$validated['name']} berhasil ditambahkan.");
    }

    /**
     * Update the status of a device belonging to the owner's cafe.
     */
    public function updateStatus(Request $request, int $id): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);
        $cafe = $this->resolveOwnerCafe($owner);

        abort_unless($cafe, 404);

        $validated = $request->validate([
            'status' => ['required', 'in:online,offline,connected,active,ready'],
        ]);

        $updated = DB::table('devices')
            ->where('id', $id)
            ->where('cafe_id', $cafe->id)
            ->update([
                'status' => $validated['status'],
                'updated_at' => now(),
            ]);

        abort_unless($updated > 0, 404);

        return back()->with('status', 'Status perangkat berhasil diperbarui.');
    }

    /**
     * Delete a device belonging to the owner's cafe.
     */
    public function destroy(Request $request, int $id): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);
        $cafe = $this->resolveOwnerCafe($owner);

        abort_unless($cafe, 404);

        $deleted = DB::table('devices')
            ->where('id', $id)
            ->where('cafe_id', $cafe->id)
            ->delete();

        abort_unless($deleted > 0, 404);

        return back()->with('status', 'Perangkat berhasil dihapus.');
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

<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\User;
use App\Services\CafePageData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CashierStaffController extends Controller
{
    /**
     * Register a new cashier for the owner's POS terminal.
     */
    public function store(Request $request, CafePageData $pageData): RedirectResponse
    {
        ['cafe' => $cafe] = $this->ownerContext($request, $pageData);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'pin' => ['required', 'digits:6'],
            'shift' => ['nullable', 'string', 'max:80'],
            'privileges' => ['nullable', 'array'],
            'privileges.*' => ['string', 'max:80'],
        ]);

        $user = $cafe->cashiers()->create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make(Str::password(32)),
            'role' => 'cashier',
            'staff_code' => $this->nextStaffCode(),
            'store_code' => $cafe->store_code,
            'cashier_pin' => Hash::make($validated['pin']),
            'phone' => $validated['phone'] ?? null,
            'shift' => $validated['shift'] ?? null,
            'pos_permissions' => $validated['privileges'] ?? [],
            'email_verified_at' => now(),
        ]);

        return back()->with(
            'status',
            "Akses kasir untuk {$user->name} ({$user->staff_code}) berhasil dibuat.",
        );
    }

    /**
     * Generate the next available staff code for the POS team.
     */
    private function nextStaffCode(): string
    {
        $usedCodes = User::query()
            ->whereNotNull('staff_code')
            ->pluck('staff_code');

        $nextNumber = max(1, $usedCodes->count() + 1);

        do {
            $candidate = 'CSR-'.str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);
            $nextNumber++;
        } while ($usedCodes->contains($candidate));

        return $candidate;
    }

    /**
     * Delete a cashier staff by staff_code.
     */
    public function destroy(Request $request, CafePageData $pageData, string $staff_code): RedirectResponse
    {
        ['owner' => $owner, 'cafe' => $cafe] = $this->ownerContext($request, $pageData);

        $cashier = User::query()
            ->where('role', 'cashier')
            ->where('cafe_id', $cafe->id)
            ->where('staff_code', $staff_code)
            ->first();

        abort_unless($cashier, 404);

        // Prevent owner from deleting themselves (safety)
        abort_if($cashier->id === $owner->id, 403, 'Tidak dapat menghapus akun Anda sendiri.');

        $cashierName = $cashier->name;
        $cashier->delete();

        return back()->with(
            'status',
            "Akses kasir untuk {$cashierName} ({$staff_code}) berhasil dihapus.",
        );
    }

    /**
     * Update a cashier's primary shift.
     */
    public function updateShift(Request $request, CafePageData $pageData, string $staff_code): RedirectResponse
    {
        ['cafe' => $cafe] = $this->ownerContext($request, $pageData);

        $validated = $request->validate([
            'shift' => ['nullable', 'string', 'max:80'],
        ]);

        $cashier = User::query()
            ->where('role', 'cashier')
            ->where('cafe_id', $cafe->id)
            ->where('staff_code', $staff_code)
            ->first();

        abort_unless($cashier, 404);

        $shift = $validated['shift'] ?? null;
        $cashier->update(['shift' => $shift]);

        $status = $shift
            ? "Shift utama {$cashier->name} ({$staff_code}) diperbarui ke {$shift}."
            : "Shift utama {$cashier->name} ({$staff_code}) dihapus.";

        return back()->with('status', $status);
    }

    /**
     * @return array{owner: User, cafe: Cafe}
     */
    private function ownerContext(Request $request, CafePageData $pageData): array
    {
        $owner = $request->user();

        abort_unless($owner instanceof User && $owner->role === 'owner', 403);

        $cafe = $pageData->cafeForUser($owner);
        abort_unless($cafe, 404);

        return [
            'owner' => $owner,
            'cafe' => $cafe,
        ];
    }
}

<?php

namespace App\Http\Controllers\Visitor;

use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FavoriteController extends Controller
{
    /** Return the authenticated visitor's favorite state for a bounded cafe set. */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->role === 'visitor'
            && $user->deactivated_at === null && $user->hasVerifiedEmail(), 403);

        $validated = $request->validate([
            'cafe_ids' => ['required', 'array', 'min:1', 'max:50'],
            'cafe_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $requestedCafeIds = array_map('intval', $validated['cafe_ids']);
        $existingCafeCount = DB::table('cafes')->whereIn('id', $requestedCafeIds)->count();
        if ($existingCafeCount !== count($requestedCafeIds)) {
            throw ValidationException::withMessages([
                'cafe_ids' => ['Satu atau beberapa gerai tidak tersedia.'],
            ]);
        }

        $favoriteCafeIds = DB::table('favorites')->where('user_id', $user->id)
            ->whereIn('cafe_id', $requestedCafeIds)
            ->pluck('cafe_id')->map(fn ($id): int => (int) $id)->all();

        return response()->json(['favoriteCafeIds' => $favoriteCafeIds])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Toggle a cafe in the authenticated user's favorites.
     */
    public function toggle(Request $request, Cafe $cafe): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->role === 'visitor', 403);

        $message = DB::transaction(function () use ($user, $cafe): string {
            $account = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($account->deactivated_at === null, 403);

            $existing = DB::table('favorites')
                ->where('user_id', $user->id)
                ->where('cafe_id', $cafe->id)
                ->first(['id']);

            if ($existing) {
                DB::table('favorites')->where('id', $existing->id)->delete();

                return "{$cafe->name} dihapus dari favorit.";
            }

            $now = now();
            DB::table('favorites')->insert([
                'user_id' => $user->id,
                'cafe_id' => $cafe->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return "{$cafe->name} disimpan ke favorit.";
        }, attempts: 3);

        return back()->with('status', $message);
    }
}

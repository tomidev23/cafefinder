<?php

namespace App\Http\Controllers\Visitor;

use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FavoriteController extends Controller
{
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

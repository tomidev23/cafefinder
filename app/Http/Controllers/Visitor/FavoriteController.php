<?php

namespace App\Http\Controllers\Visitor;

use App\Http\Controllers\Controller;
use App\Models\Cafe;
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

        abort_unless($user, 401);

        $existing = DB::table('favorites')
            ->where('user_id', $user->id)
            ->where('cafe_id', $cafe->id)
            ->first(['id']);

        if ($existing) {
            DB::table('favorites')->where('id', $existing->id)->delete();

            return back()->with('status', "{$cafe->name} dihapus dari favorit.");
        }

        $now = now();

        DB::table('favorites')->insert([
            'user_id' => $user->id,
            'cafe_id' => $cafe->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return back()->with('status', "{$cafe->name} disimpan ke favorit.");
    }
}

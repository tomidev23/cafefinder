<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class VisitorAnonymizer
{
    public function anonymize(User $visitor): void
    {
        DB::transaction(function () use ($visitor): void {
            $account = User::query()->lockForUpdate()->findOrFail($visitor->id);
            abort_unless($account->role === UserRole::VISITOR->value && $account->deactivated_at === null, 403);

            $now = now();
            $cafeIds = DB::table('reviews')->where('user_id', $account->id)
                ->distinct()->orderBy('cafe_id')->pluck('cafe_id');
            DB::table('cafes')->whereIn('id', $cafeIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $reviewIds = DB::table('review_votes')->where('user_id', $account->id)->pluck('review_id');

            DB::table('review_votes')->where('user_id', $account->id)->delete();
            foreach ($reviewIds as $reviewId) {
                DB::table('reviews')->where('id', $reviewId)->update([
                    'helpful_count' => DB::table('review_votes')->where('review_id', $reviewId)->where('helpful', true)->count(),
                ]);
            }

            DB::table('favorites')->where('user_id', $account->id)->delete();
            DB::table('cupping_registrations')->where('user_id', $account->id)->delete();
            DB::table('shift_assignments')->where('user_id', $account->id)->delete();
            DB::table('vouchers')->where('user_id', $account->id)->whereNull('used_at')
                ->whereNotIn('id', DB::table('orders')->whereNotNull('voucher_id')->select('voucher_id'))
                ->delete();
            DB::table('loyalty_rewards')->where('user_id', $account->id)->whereNull('redeemed_at')->delete();

            DB::table('reviews')->where('user_id', $account->id)->update([
                'category' => null, 'order_id' => null, 'moderation_pending_at' => $now, 'updated_at' => $now,
            ]);
            $reviewVisibility = app(ReviewVisibility::class);
            foreach ($cafeIds as $cafeId) {
                $reviewVisibility->reconcileCafe((int) $cafeId);
            }
            DB::table('review_replies')->where('user_id', $account->id)->update([
                'moderation_pending_at' => $now, 'updated_at' => $now,
            ]);
            $orderIds = DB::table('orders')->where('user_id', $account->id)->pluck('id');
            DB::table('order_items')->whereIn('order_id', $orderIds)->update(['options' => null, 'updated_at' => $now]);
            DB::table('orders')->where('user_id', $account->id)->update([
                'user_id' => null, 'note' => null, 'updated_at' => $now,
            ]);
            DB::table('reservations')->where('user_id', $account->id)->update([
                'notes' => null, 'updated_at' => $now,
            ]);
            DB::table('loyalty_rewards')->where('user_id', $account->id)->whereNotNull('redeemed_at')
                ->update(['name' => 'Reward anonim', 'updated_at' => $now]);

            DB::table('password_reset_tokens')->where('email', $account->email)->delete();
            DB::table('sessions')->where('user_id', $account->id)->delete();

            if (Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                    ->where('tokenable_id', $account->id)->delete();
            }

            if (Schema::hasTable('notifications')) {
                DB::table('notifications')->where('notifiable_type', User::class)
                    ->where('notifiable_id', $account->id)->delete();
            }

            $account->forceFill([
                'name' => 'Pengunjung Anonim',
                'email' => 'anon-'.Str::uuid().'@deleted.invalid',
                'email_verified_at' => null,
                'password' => Hash::make(Str::random(80)),
                'phone' => null,
                'google_id' => null,
                'remember_token' => null,
                'staff_code' => null,
                'store_code' => null,
                'cashier_pin' => null,
                'shift' => null,
                'pos_permissions' => null,
                'deactivated_at' => $now,
            ])->save();
        }, attempts: 3);
    }
}

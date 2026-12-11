<?php

namespace App\Services\Admin;

use App\Models\PlatformAuditLog;
use App\Models\User;
use App\Services\ReviewVisibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdministrativeReviewModeration
{
    public const REASON_CODES = [
        'spam', 'harassment', 'inappropriate_content', 'personal_information',
        'fraudulent_review', 'policy_violation', 'restored_after_review',
    ];

    public function setReviewHidden(User $actor, int $reviewId, bool $hidden, ?string $reasonCode = null): void
    {
        DB::transaction(function () use ($actor, $reviewId, $hidden, $reasonCode): void {
            $actor = $this->lockAdministrator($actor);
            $cafeId = DB::table('reviews')->where('id', $reviewId)->value('cafe_id');
            abort_unless($cafeId !== null, 404);
            DB::table('cafes')->where('id', $cafeId)->lockForUpdate()->first();
            $review = DB::table('reviews')->where('id', $reviewId)->lockForUpdate()->first();
            abort_unless($review !== null, 404);
            $this->assertTransition((bool) $review->admin_hidden_at, $hidden, $reasonCode);

            $before = [
                'admin_hidden' => $review->admin_hidden_at !== null,
                'reason_code' => $review->admin_hidden_reason_code,
                'privacy_hold' => $review->moderation_pending_at !== null,
            ];
            $now = now();
            DB::table('reviews')->where('id', $reviewId)->update([
                'admin_hidden_at' => $hidden ? $now : null,
                'admin_hidden_reason_code' => $hidden ? $reasonCode : null,
                'updated_at' => $now,
            ]);

            app(ReviewVisibility::class)->reconcileCafe((int) $cafeId);
            $this->appendAudit($actor, $hidden ? 'review.hidden' : 'review.restored', 'review', $reviewId, [
                'before' => $before,
                'after' => [
                    'admin_hidden' => $hidden,
                    'reason_code' => $hidden ? $reasonCode : null,
                    'privacy_hold' => $review->moderation_pending_at !== null,
                ],
                'reason_code' => $reasonCode,
            ]);
        }, attempts: 3);
    }

    public function setReplyHidden(User $actor, int $replyId, bool $hidden, ?string $reasonCode = null): void
    {
        DB::transaction(function () use ($actor, $replyId, $hidden, $reasonCode): void {
            $actor = $this->lockAdministrator($actor);
            $target = DB::table('review_replies')->join('reviews', 'reviews.id', '=', 'review_replies.review_id')
                ->where('review_replies.id', $replyId)->first(['reviews.cafe_id', 'reviews.id as review_id']);
            abort_unless($target !== null, 404);
            DB::table('cafes')->where('id', $target->cafe_id)->lockForUpdate()->first();
            $review = DB::table('reviews')->where('id', $target->review_id)->lockForUpdate()->first();
            abort_unless($review !== null, 404);
            $reply = DB::table('review_replies')->where('id', $replyId)->where('review_id', $review->id)->lockForUpdate()->first();
            abort_unless($reply !== null, 404);
            $this->assertTransition((bool) $reply->admin_hidden_at, $hidden, $reasonCode);

            $before = [
                'admin_hidden' => $reply->admin_hidden_at !== null,
                'reason_code' => $reply->admin_hidden_reason_code,
                'privacy_hold' => $reply->moderation_pending_at !== null || $review->moderation_pending_at !== null,
            ];
            $now = now();
            DB::table('review_replies')->where('id', $replyId)->update([
                'admin_hidden_at' => $hidden ? $now : null,
                'admin_hidden_reason_code' => $hidden ? $reasonCode : null,
                'updated_at' => $now,
            ]);

            $this->appendAudit($actor, $hidden ? 'review_reply.hidden' : 'review_reply.restored', 'review_reply', $replyId, [
                'before' => $before,
                'after' => [
                    'admin_hidden' => $hidden,
                    'reason_code' => $hidden ? $reasonCode : null,
                    'privacy_hold' => $reply->moderation_pending_at !== null || $review->moderation_pending_at !== null,
                ],
                'reason_code' => $reasonCode,
            ]);
        }, attempts: 3);
    }

    private function lockAdministrator(User $actor): User
    {
        $locked = User::query()->whereKey($actor->id)->where('role', 'admin')->whereNull('deactivated_at')
            ->whereNotNull('email_verified_at')->lockForUpdate()->first();
        abort_unless($locked instanceof User, 403, 'Akun administrator tidak aktif atau belum terverifikasi.');

        return $locked;
    }

    private function assertTransition(bool $currentlyHidden, bool $hidden, ?string $reasonCode): void
    {
        if ($currentlyHidden === $hidden) {
            throw ValidationException::withMessages(['action' => 'Status konten sudah sesuai. Muat ulang halaman untuk melihat status terbaru.']);
        }

        if (! in_array($reasonCode, self::REASON_CODES, true)) {
            throw ValidationException::withMessages(['reason_code' => 'Pilih alasan moderasi yang valid.']);
        }
    }

    /** @param array{before: array<string, bool|string|null>, after: array<string, bool|string|null>} $metadata */
    private function appendAudit(User $actor, string $action, string $targetType, int $targetId, array $metadata): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => (string) $targetId,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}

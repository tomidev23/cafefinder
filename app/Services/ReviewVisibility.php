<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ReviewVisibility
{
    public function publicReviews(?int $cafeId = null): Builder
    {
        $query = DB::table('reviews')->whereNull('reviews.moderation_pending_at')
            ->whereNull('reviews.admin_hidden_at');

        return $cafeId === null ? $query : $query->where('reviews.cafe_id', $cafeId);
    }

    public function publicReplies(?int $reviewId = null): Builder
    {
        return DB::table('review_replies')->join('reviews', 'reviews.id', '=', 'review_replies.review_id')
            ->whereNull('reviews.moderation_pending_at')->whereNull('reviews.admin_hidden_at')
            ->whereNull('review_replies.moderation_pending_at')->whereNull('review_replies.admin_hidden_at')
            ->when($reviewId !== null, fn (Builder $query) => $query->where('review_replies.review_id', $reviewId));
    }

    public function applyToReviewQuery(Builder $query, string $table = 'reviews'): Builder
    {
        return $query->whereNull("{$table}.moderation_pending_at")->whereNull("{$table}.admin_hidden_at");
    }

    public function applyToReplyQuery(Builder $query, string $replyTable = 'review_replies', string $reviewTable = 'reviews'): Builder
    {
        return $query->whereNull("{$reviewTable}.moderation_pending_at")
            ->whereNull("{$reviewTable}.admin_hidden_at")
            ->whereNull("{$replyTable}.moderation_pending_at")
            ->whereNull("{$replyTable}.admin_hidden_at");
    }

    public function reconcileCafe(int $cafeId): void
    {
        $stats = $this->publicReviews($cafeId)->selectRaw('COUNT(*) as total, AVG(reviews.rating) as average_rating')->first();

        DB::table('cafes')->where('id', $cafeId)->update([
            'reviews_count' => (int) ($stats->total ?? 0),
            'rating' => (int) ($stats->total ?? 0) > 0 ? round((float) $stats->average_rating, 1) : 0,
        ]);
    }

    public function visibilityStatus(bool $adminHidden, bool $privacyHold): string
    {
        return match (true) {
            $adminHidden && $privacyHold => 'admin_hidden_privacy_hold',
            $adminHidden => 'admin_hidden',
            $privacyHold => 'privacy_hold',
            default => 'visible',
        };
    }
}

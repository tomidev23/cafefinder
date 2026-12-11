<?php

namespace App\Http\Controllers\Visitor;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\User;
use App\Services\ReviewVisibility;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReviewController extends Controller
{
    /**
     * Store a new review from a visitor.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);
        abort_unless($user->role === UserRole::VISITOR->value, 403);

        $validated = $request->validate([
            'cafe_id' => ['required', 'integer', 'exists:cafes,id'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'category' => ['nullable', 'string', 'max:120'],
            'content' => ['required', 'string', 'min:5', 'max:1000'],
            'order_id' => ['nullable', 'integer'],
        ]);

        try {
            DB::transaction(function () use ($user, $validated): void {
                $this->lockVisitor($user);
                Cafe::query()->whereKey($validated['cafe_id'])->lockForUpdate()->firstOrFail();
                $order = null;

                if (isset($validated['order_id'])) {
                    $order = DB::table('orders')
                        ->where('id', $validated['order_id'])
                        ->where('user_id', $user->id)
                        ->where('cafe_id', $validated['cafe_id'])
                        ->where('status', 'completed')
                        ->lockForUpdate()
                        ->first();
                }

                $orderId = null;

                if ($order !== null && DB::table('payments')
                    ->where('order_id', $order->id)
                    ->where('status', 'paid')
                    ->exists()) {
                    $orderId = (int) $order->id;
                }

                if ($orderId !== null && DB::table('reviews')->where('order_id', $orderId)->exists()) {
                    throw ValidationException::withMessages([
                        'order_id' => 'Pesanan ini sudah digunakan untuk ulasan.',
                    ]);
                }

                DB::table('reviews')->insert([
                    'cafe_id' => $validated['cafe_id'],
                    'user_id' => $user->id,
                    'order_id' => $orderId,
                    'rating' => $validated['rating'],
                    'category' => $validated['category'] ?? null,
                    'content' => $validated['content'],
                    'verified' => $orderId !== null,
                    'helpful_count' => 0,
                    'published_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                app(ReviewVisibility::class)->reconcileCafe((int) $validated['cafe_id']);
            });
        } catch (UniqueConstraintViolationException $exception) {
            $isOrderReviewDuplicate = $exception->index === 'reviews_order_id_unique'
                || ($exception->index === null && $exception->columns === ['order_id']);

            if (! $isOrderReviewDuplicate) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'order_id' => 'Pesanan ini sudah digunakan untuk ulasan.',
            ]);
        }

        return back()->with('status', 'Ulasan Anda berhasil dipublikasikan.');
    }

    /**
     * Store a comment/reply on a review.
     */
    public function storeReply(Request $request, int $review): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->role === UserRole::VISITOR->value, 403);

        $validated = $request->validate([
            'content' => ['required', 'string', 'min:2', 'max:500'],
        ]);

        DB::transaction(function () use ($user, $review, $validated): void {
            $this->lockVisitor($user);
            $cafeId = DB::table('reviews')->where('id', $review)->value('cafe_id');
            abort_unless($cafeId !== null, 404);
            Cafe::query()->whereKey($cafeId)->lockForUpdate()->firstOrFail();
            $reviewRecord = DB::table('reviews')->where('id', $review)->lockForUpdate()->first();
            abort_unless($reviewRecord !== null && app(ReviewVisibility::class)->publicReviews((int) $cafeId)
                ->where('reviews.id', $review)->exists(), 404);

            DB::table('review_replies')->insert([
                'review_id' => $review,
                'user_id' => $user->id,
                'content' => $validated['content'],
                'replied_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return back()->with('status', 'Komentar berhasil ditambahkan.');
    }

    /**
     * Store an owner's response to a review for their cafe.
     */
    public function storeOwnerReply(Request $request, int $review): RedirectResponse
    {
        $owner = $request->user();

        abort_unless($owner && $owner->role === 'owner', 403);
        $cafe = $owner->ownedCafe()->first();
        abort_unless($cafe, 403);
        abort_unless(
            DB::table('reviews')
                ->where('id', $review)
                ->where('cafe_id', $cafe->id)
                ->exists(),
            404,
        );

        $validated = $request->validate([
            'content' => ['required', 'string', 'min:2', 'max:500'],
        ]);

        DB::transaction(function () use ($owner, $cafe, $review, $validated): void {
            Cafe::query()->whereKey($cafe->id)->lockForUpdate()->firstOrFail();
            $reviewRecord = DB::table('reviews')->where('id', $review)->where('cafe_id', $cafe->id)->lockForUpdate()->first();
            abort_unless($reviewRecord !== null && app(ReviewVisibility::class)->publicReviews((int) $cafe->id)
                ->where('reviews.id', $review)->exists(), 404);

            $hasOwnerReply = DB::table('review_replies')->where('review_id', $review)->where('user_id', $owner->id)->exists();
            abort_if($hasOwnerReply, 409, 'An owner response already exists for this review.');

            DB::table('review_replies')->insert([
                'review_id' => $review,
                'user_id' => $owner->id,
                'content' => $validated['content'],
                'replied_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return back()->with('status', 'Balasan ulasan berhasil disimpan.');
    }

    /**
     * Toggle helpful vote on a review.
     */
    public function toggleHelpful(Request $request, int $review): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->role === UserRole::VISITOR->value, 403);

        DB::transaction(function () use ($user, $review): void {
            $this->lockVisitor($user);
            $cafeId = DB::table('reviews')->where('id', $review)->value('cafe_id');
            abort_unless($cafeId !== null, 404);
            Cafe::query()->whereKey($cafeId)->lockForUpdate()->firstOrFail();
            $reviewRecord = DB::table('reviews')->where('id', $review)->lockForUpdate()->first();
            abort_unless($reviewRecord !== null && app(ReviewVisibility::class)->publicReviews((int) $cafeId)
                ->where('reviews.id', $review)->exists(), 404);
            $existing = DB::table('review_votes')
                ->where('review_id', $review)
                ->where('user_id', $user->id)
                ->first();

            if ($existing) {
                DB::table('review_votes')
                    ->where('id', $existing->id)
                    ->delete();
            } else {
                DB::table('review_votes')->insert([
                    'review_id' => $review,
                    'user_id' => $user->id,
                    'helpful' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $helpfulCount = DB::table('review_votes')
                ->where('review_id', $review)
                ->where('helpful', true)
                ->count();

            DB::table('reviews')
                ->where('id', $review)
                ->update([
                    'helpful_count' => $helpfulCount,
                    'updated_at' => now(),
                ]);
        });

        return back();
    }

    private function lockVisitor(User $visitor): void
    {
        $account = User::query()->lockForUpdate()->findOrFail($visitor->id);
        abort_unless($account->role === UserRole::VISITOR->value && $account->deactivated_at === null, 403);
    }
}

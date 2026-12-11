<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VisitorReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_visitor_dashboard_includes_latest_review_comments_and_helpful_vote(): void
    {
        $cafe = Cafe::factory()->create([
            'name' => 'Common Grounds Batam',
            'area' => 'Penuin',
            'image' => '/images/cafe-placeholder.svg',
        ]);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $reviewId = DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'rating' => 5,
            'category' => 'Manual Brew',
            'content' => 'Seduhan yang bersih dan seimbang.',
            'verified' => true,
            'helpful_count' => 1,
            'published_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('review_replies')->insert([
            'review_id' => $reviewId,
            'user_id' => $visitor->id,
            'content' => 'Terima kasih atas ulasannya.',
            'replied_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('review_votes')->insert([
            'review_id' => $reviewId,
            'user_id' => $visitor->id,
            'helpful' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($visitor)
            ->get(route('dashboard.role', ['role' => 'visitor']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('latestVerifiedReview.id', $reviewId)
                ->where('latestVerifiedReview.cafeName', 'Common Grounds Batam')
                ->where('latestVerifiedReview.cafeArea', 'Penuin')
                ->where('latestVerifiedReview.helpfulCount', 1)
                ->where('latestVerifiedReview.hasVotedHelpful', true)
                ->where('latestVerifiedReview.commentsCount', 1)
                ->where('latestVerifiedReview.comments.0.content', 'Terima kasih atas ulasannya.'));
    }

    public function test_visitor_can_submit_a_comment_on_a_review(): void
    {
        $cafe = Cafe::factory()->create();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $reviewId = DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'rating' => 4,
            'content' => 'Kopi dan suasananya menyenangkan.',
            'verified' => false,
            'helpful_count' => 0,
            'published_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $dashboardUrl = route('dashboard.role', ['role' => 'visitor']);

        $this->actingAs($visitor)
            ->from($dashboardUrl)
            ->post(route('visitor.reviews.replies.store', $reviewId), [
                'content' => 'Terima kasih sudah berbagi pengalaman.',
            ])
            ->assertRedirect($dashboardUrl);

        $this->assertDatabaseHas('review_replies', [
            'review_id' => $reviewId,
            'user_id' => $visitor->id,
            'content' => 'Terima kasih sudah berbagi pengalaman.',
        ]);
    }

    public function test_visitor_can_save_a_helpful_vote_for_a_review(): void
    {
        $cafe = Cafe::factory()->create();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $reviewId = DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'rating' => 4,
            'content' => 'Kopi dan suasananya menyenangkan.',
            'verified' => false,
            'helpful_count' => 0,
            'published_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $dashboardUrl = route('dashboard.role', ['role' => 'visitor']);

        $this->actingAs($visitor)
            ->from($dashboardUrl)
            ->post(route('visitor.reviews.helpful', $reviewId))
            ->assertRedirect($dashboardUrl);

        $this->assertDatabaseHas('review_votes', [
            'review_id' => $reviewId,
            'user_id' => $visitor->id,
            'helpful' => true,
        ]);
        $this->assertDatabaseHas('reviews', [
            'id' => $reviewId,
            'helpful_count' => 1,
        ]);
    }

    #[DataProvider('nonVisitorRoles')]
    public function test_non_visitors_cannot_comment_or_vote_on_reviews(string $role): void
    {
        $cafe = Cafe::factory()->create();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $user = User::factory()->create([
            'role' => $role,
            'cashier_pin' => $role === 'cashier' ? Hash::make('738291') : null,
        ]);
        $reviewId = DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'rating' => 4,
            'content' => 'Ulasan untuk pengujian akses.',
            'verified' => false,
            'helpful_count' => 0,
            'published_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        ($role === 'admin' ? $this->actingAsAdmin($user) : $this->actingAsWithCashierSession($user))
            ->post(route('visitor.reviews.replies.store', $reviewId), [
                'content' => 'Komentar yang tidak diizinkan.',
            ])
            ->assertForbidden();

        ($role === 'admin' ? $this->actingAsAdmin($user) : $this->actingAsWithCashierSession($user))
            ->post(route('visitor.reviews.helpful', $reviewId))
            ->assertForbidden();

        $this->assertDatabaseCount('review_replies', 0);
        $this->assertDatabaseCount('review_votes', 0);
    }

    public static function nonVisitorRoles(): array
    {
        return [
            'owner' => ['owner'],
            'cashier' => ['cashier'],
            'admin' => ['admin'],
        ];
    }

    #[DataProvider('nonOwnerRoles')]
    public function test_cashiers_and_admins_cannot_submit_owner_replies(string $role): void
    {
        $cafe = Cafe::factory()->create(['store_code' => 'CF-OWNER1']);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $user = User::factory()->create([
            'role' => $role,
            'store_code' => 'CF-OWNER1',
            'cashier_pin' => $role === 'cashier' ? Hash::make('738291') : null,
        ]);
        $reviewId = DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'rating' => 5,
            'content' => 'Ulasan untuk pengujian role owner.',
            'verified' => false,
            'helpful_count' => 0,
            'published_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        ($role === 'admin' ? $this->actingAsAdmin($user) : $this->actingAsWithCashierSession($user))
            ->post(route('owner.reviews.replies.store', $reviewId), [
                'content' => 'Balasan yang tidak diizinkan.',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('review_replies', 0);
    }

    public static function nonOwnerRoles(): array
    {
        return [
            'cashier' => ['cashier'],
            'admin' => ['admin'],
        ];
    }

    public function test_owner_can_reply_only_to_reviews_for_their_cafe_and_dashboard_loads_reply(): void
    {
        $cafe = Cafe::factory()->create(['store_code' => 'CF-OWNER1']);
        $anotherCafe = Cafe::factory()->create(['store_code' => 'CF-OWNER2']);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => 'CF-OWNER1',
        ]);
        $cafe->owner()->associate($owner)->save();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $reviewId = DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'rating' => 5,
            'content' => 'Pelayanan dan kopi sangat baik.',
            'verified' => true,
            'helpful_count' => 0,
            'published_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherReviewId = DB::table('reviews')->insertGetId([
            'cafe_id' => $anotherCafe->id,
            'user_id' => $visitor->id,
            'rating' => 4,
            'content' => 'Suasananya nyaman untuk bekerja.',
            'verified' => false,
            'helpful_count' => 0,
            'published_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $dashboardUrl = route('dashboard.role', ['role' => 'owner']);

        $this->actingAs($owner)
            ->from($dashboardUrl)
            ->post(route('owner.reviews.replies.store', $reviewId), [
                'content' => 'Terima kasih sudah berkunjung.',
            ])
            ->assertRedirect($dashboardUrl);

        $this->assertDatabaseHas('review_replies', [
            'review_id' => $reviewId,
            'user_id' => $owner->id,
            'content' => 'Terima kasih sudah berkunjung.',
        ]);

        $this->actingAs($visitor)
            ->post(route('owner.reviews.replies.store', $reviewId), [
                'content' => 'Pengunjung tidak boleh membalas sebagai pemilik.',
            ])
            ->assertForbidden();

        $this->actingAs($owner)
            ->post(route('owner.reviews.replies.store', $reviewId), [
                'content' => 'Balasan duplikat.',
            ])
            ->assertConflict();

        $this->actingAs($owner)
            ->post(route('owner.reviews.replies.store', $otherReviewId), [
                'content' => 'Balasan untuk gerai lain.',
            ])
            ->assertNotFound();

        $this->actingAs($owner)
            ->get($dashboardUrl)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('reviews', 1)
                ->where('reviewMetrics.totalReviews', 1)
                ->where('reviewMetrics.responseRate', '100%')
                ->where('reviewMetrics.positiveRate', '100%')
                ->where('ratingDistribution.0.count', 1)
                ->where('reviews.0.ownerReply.text', 'Terima kasih sudah berkunjung.'));
    }

    public function test_owner_without_store_code_cannot_reply_to_a_cafe_without_store_code(): void
    {
        $cafe = Cafe::factory()->create(['store_code' => null]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'store_code' => null,
        ]);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $reviewId = DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'rating' => 5,
            'content' => 'Ulasan untuk cafe tanpa tenant.',
            'verified' => false,
            'helpful_count' => 0,
            'published_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->post(route('owner.reviews.replies.store', $reviewId), [
                'content' => 'Balasan tanpa gerai valid.',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('review_replies', 0);
    }
}

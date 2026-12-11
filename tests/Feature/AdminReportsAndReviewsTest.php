<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use App\Services\ReviewVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminReportsAndReviewsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admin_can_access_reports_reviews_and_platform_settings(): void
    {
        foreach (['visitor', 'owner', 'cashier'] as $role) {
            $user = User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
            $this->assertFalse($this->actingAs($user)->get(route('admin.reports.index'))->isSuccessful());
            $this->assertFalse($this->get(route('admin.reviews.index'))->isSuccessful());
            $this->assertFalse($this->get(route('admin.settings.index'))->isSuccessful());
            $this->assertFalse($this->patch(route('admin.reviews.hide', 1), ['reason_code' => 'spam', 'current_password' => 'password'])->isSuccessful());
        }
    }

    public function test_reviews_are_paginated_and_anonymized_content_and_identity_are_not_exposed(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $visitor = User::factory()->create(['role' => 'visitor', 'name' => 'Private Visitor', 'email' => 'private@example.test']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $visible = $this->review($cafe, $visitor, 'Helpful public feedback', 5);
        $held = $this->review($cafe, $visitor, 'private phone 081234567890', 1, now());
        DB::table('review_replies')->insert([
            'review_id' => $held, 'user_id' => $owner->id, 'content' => 'reply contains personal information',
            'moderation_pending_at' => now(), 'replied_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->get(route('admin.reviews.index', ['period' => 'today']))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Reviews/Index')
                ->where('reviews.total', 2)->where('reviews.data.0.visibility', 'privacy_hold')
                ->where('reviews.data.0.content', null)->where('ratingDistribution.4.count', 1)->where('ratingDistribution.0.count', 0)
                ->missing('reviews.data.0.user_id')->missing('reviews.data.0.email'));

        $this->get(route('admin.reviews.show', $held))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Reviews/Show')
                ->where('review.content', null)->where('replies.0.content', null)
                ->missing('review.user')->missing('replies.0.user')->missing('review.email'));
        $this->get(route('admin.reviews.show', $visible))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Reviews/Show')->where('review.content', 'Helpful public feedback'));
    }

    public function test_review_search_and_pagination_are_applied_by_the_server(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        for ($index = 0; $index < 21; $index++) {
            $this->review($cafe, $visitor, 'Searchable feedback '.$index, 4);
        }

        $this->actingAsAdmin($admin)->get(route('admin.reviews.index', [
            'period' => 'today', 'search' => 'Searchable feedback', 'rating' => 4, 'page' => 2,
        ]))->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Reviews/Index')
            ->where('reviews.total', 21)->where('reviews.current_page', 2)->has('reviews.data', 1)
            ->where('filters.search', 'Searchable feedback')->where('filters.rating', '4'));
    }

    public function test_reports_separate_order_values_from_paid_payments_without_double_counting(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['archived_at' => now()]);
        $order = DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id, 'order_code' => 'VIS-REPORT-001', 'order_type' => 'visitor', 'status' => 'pending',
            'subtotal' => '100.50', 'discount_amount' => '0.00', 'tax_amount' => '0.00', 'total_amount' => '100.50',
            'ordered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['Tea one', 'Tea two'] as $name) {
            $menuId = DB::table('menu_items')->insertGetId([
                'cafe_id' => $cafe->id, 'name' => $name, 'price' => '50.25', 'in_stock' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('order_items')->insert([
                'order_id' => $order, 'menu_item_id' => $menuId, 'quantity' => 1,
                'unit_price' => '50.25', 'total_price' => '50.25', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('payments')->insert([
            'order_id' => $order, 'method' => 'cash_on_site', 'status' => 'paid', 'amount' => '100.50',
            'paid_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->get(route('admin.reports.index', ['period' => 'today']))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Reports/Index')
                ->where('stats.orders.visitor', 1)->where('stats.orders.visitorValue', '100.50')
                ->where('stats.orders.pending', 1)->where('stats.payments.successfulCount', 1)
                ->where('stats.payments.successfulValue', '100.50')->where('trends.visitorOrders.0.value', 1)
                ->missing('stats.platformRevenue'));
    }

    public function test_csv_export_escapes_formula_like_text_and_limits_report_columns(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['name' => '=HYPERLINK("https://evil.test")']);
        DB::table('orders')->insert([
            'cafe_id' => $cafe->id, 'order_code' => 'VIS-CSV-001', 'order_type' => 'visitor', 'status' => 'pending',
            'subtotal' => '1.00', 'discount_amount' => '0.00', 'tax_amount' => '0.00', 'total_amount' => '1.00',
            'ordered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAsAdmin($admin)->get(route('admin.reports.export', ['type' => 'orders', 'period' => 'today']))
            ->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('user_id', $csv);
        $this->assertStringNotContainsString('email', $csv);
    }

    public function test_payment_csv_uses_paid_at_for_successful_payments_and_created_at_for_other_statuses(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $inside = CarbonImmutable::parse('2026-12-12 12:00:00', 'Asia/Jakarta')->utc();
        $outside = $inside->subDays(3);
        $orderId = DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id, 'order_code' => 'VIS-PAID-AT-CSV', 'order_type' => 'visitor', 'status' => 'pending',
            'subtotal' => '25.00', 'discount_amount' => '0.00', 'tax_amount' => '0.00', 'total_amount' => '25.00',
            'ordered_at' => $inside, 'created_at' => $inside, 'updated_at' => $inside,
        ]);
        DB::table('payments')->insert([
            ['order_id' => $orderId, 'method' => 'cash_on_site', 'status' => 'paid', 'amount' => '25.00',
                'paid_at' => $inside, 'created_at' => $outside, 'updated_at' => $outside],
            ['order_id' => $orderId, 'method' => 'qris', 'status' => 'pending', 'amount' => '25.00',
                'paid_at' => null, 'created_at' => $inside, 'updated_at' => $inside],
            ['order_id' => $orderId, 'method' => 'cash_on_site', 'status' => 'paid', 'amount' => '25.00',
                'paid_at' => $outside, 'created_at' => $inside, 'updated_at' => $inside],
        ]);

        $csv = $this->actingAsAdmin($admin)->get(route('admin.reports.export', [
            'type' => 'payments', 'period' => 'custom', 'from' => '2026-12-12', 'to' => '2026-12-12',
        ]))->assertOk()->streamedContent();

        $this->assertSame(3, substr_count($csv, "\n"));
        $this->assertStringContainsString('VIS-PAID-AT-CSV', $csv);
        $this->assertSame(2, substr_count($csv, 'VIS-PAID-AT-CSV'));
    }

    public function test_reports_filter_date_range_uses_jakarta_day_boundaries_and_settings_hide_secrets(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $this->review($cafe, User::factory()->create(['role' => 'visitor']), 'Boundary visible review', 4);
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00', 'Asia/Jakarta'));
        $this->actingAsAdmin($admin)->get(route('admin.reports.index', ['period' => 'custom', 'from' => '2026-12-12', 'to' => '2026-12-12']))
            ->assertOk()->assertInertia(fn ($page) => $page->where('timezone', 'Asia/Jakarta')->where('filters.from', '2026-12-12'));

        $this->get(route('admin.settings.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Settings/Index')->where('readOnly', true)
                ->missing('appKey')->missing('databasePassword')->missing('smtpPassword')->missing('apiKey'));
        $this->get(route('admin.reports.index', ['period' => 'custom', 'from' => '2024-01-01', 'to' => '2026-12-12']))
            ->assertStatus(422);
    }

    public function test_administrative_moderation_is_audited_and_preserves_privacy_hold_on_restore(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $owner = User::factory()->create(['role' => 'owner']);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['rating' => 4.0, 'reviews_count' => 2]);
        $reviewId = $this->review($cafe, $visitor, 'A public review content', 5);
        $privacyReviewId = $this->review($cafe, $visitor, 'Private review content', 1, now());
        $replyId = DB::table('review_replies')->insertGetId([
            'review_id' => $reviewId, 'user_id' => $owner->id, 'content' => 'Owner response', 'replied_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->patch(route('admin.reviews.hide', $reviewId), ['reason_code' => 'spam', 'current_password' => 'password'])->assertRedirect();
        $this->assertSame(0, DB::table('cafes')->where('id', $cafe->id)->value('reviews_count'));
        $this->assertEquals(0, (float) DB::table('cafes')->where('id', $cafe->id)->value('rating'));
        $this->getJson(route('api.cafes.show', $cafe->id))->assertOk()
            ->assertJsonPath('data.reviews_count', 0)->assertJsonPath('data.rating', null);

        $this->patch(route('admin.reviews.restore', $reviewId), ['reason_code' => 'restored_after_review', 'current_password' => 'password'])->assertRedirect();
        $this->assertSame(1, DB::table('cafes')->where('id', $cafe->id)->value('reviews_count'));

        $this->patch(route('admin.reviews.hide', $privacyReviewId), ['reason_code' => 'personal_information', 'current_password' => 'password'])->assertRedirect();
        $this->patch(route('admin.reviews.restore', $privacyReviewId), ['reason_code' => 'restored_after_review', 'current_password' => 'password'])->assertRedirect();
        $this->assertNotNull(DB::table('reviews')->where('id', $privacyReviewId)->value('moderation_pending_at'));
        $this->assertNull(DB::table('reviews')->where('id', $privacyReviewId)->value('admin_hidden_at'));

        $this->patch(route('admin.review-replies.hide', $replyId), ['reason_code' => 'policy_violation', 'current_password' => 'password'])->assertRedirect();
        $this->assertSame(1, DB::table('cafes')->where('id', $cafe->id)->value('reviews_count'));
        $this->patch(route('admin.review-replies.restore', $replyId), ['reason_code' => 'restored_after_review', 'current_password' => 'password'])->assertRedirect();
        $this->assertSame(6, DB::table('platform_audit_logs')->whereIn('action', [
            'review.hidden', 'review.restored', 'review_reply.hidden', 'review_reply.restored',
        ])->count());
        $this->assertStringNotContainsString('Private review content', json_encode(DB::table('platform_audit_logs')->get(), JSON_THROW_ON_ERROR));
    }

    public function test_admin_mutations_require_current_password_and_do_not_flash_it(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();

        $this->actingAsAdmin($admin)->patch(route('admin.cafes.suspend', $cafe->id), [
            'reason_code' => 'risk_review', 'current_password' => 'wrong-password',
        ])->assertSessionHasErrors('current_password')->assertSessionMissing('_old_input.current_password');

        $this->assertNull($cafe->fresh()->suspended_at);
        $this->assertDatabaseCount('platform_audit_logs', 0);

        $this->patch(route('admin.cafes.suspend', $cafe->id), [
            'reason_code' => 'risk_review', 'current_password' => 'password',
        ])->assertRedirect();
        $this->assertNotNull($cafe->fresh()->suspended_at);
    }

    public function test_audit_log_target_filter_includes_review_targets(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        DB::table('platform_audit_logs')->insert([
            'actor_id' => $admin->id, 'action' => 'review.hidden', 'target_type' => 'review', 'target_id' => '24',
            'metadata' => json_encode(['reason_code' => 'spam']), 'created_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->get(route('admin.audit.index', ['target_type' => 'review']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('logs.total', 1)->where('logs.data.0.targetType', 'review'));
    }

    public function test_hidden_reviews_and_replies_cannot_be_accessed_through_visitor_actions(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $owner = User::factory()->create(['role' => 'owner']);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $reviewId = $this->review($cafe, $visitor, 'Public review content', 5);
        $replyId = DB::table('review_replies')->insertGetId([
            'review_id' => $reviewId, 'user_id' => $owner->id, 'content' => 'Owner response', 'replied_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->patch(route('admin.reviews.hide', $reviewId), ['reason_code' => 'spam', 'current_password' => 'password'])->assertRedirect();
        $this->actingAs($visitor)->get(route('dashboard.role', 'visitor'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('latestVerifiedReview', null));
        $this->actingAs($visitor)->post(route('visitor.reviews.replies.store', $reviewId), ['content' => 'New comment'])->assertNotFound();
        $this->post(route('visitor.reviews.helpful', $reviewId))->assertNotFound();
        $this->actingAs($owner)->post(route('owner.reviews.replies.store', $reviewId), ['content' => 'Another response'])->assertNotFound();

        $this->actingAsAdmin($admin)->patch(route('admin.reviews.restore', $reviewId), ['reason_code' => 'restored_after_review', 'current_password' => 'password'])->assertRedirect();
        $this->patch(route('admin.review-replies.hide', $replyId), ['reason_code' => 'harassment', 'current_password' => 'password'])->assertRedirect();
        $this->actingAs($visitor)->post(route('visitor.reviews.replies.store', $reviewId), ['content' => 'New comment'])->assertRedirect();
        $this->assertSame(0, app(ReviewVisibility::class)->publicReplies()->where('review_replies.id', $replyId)->count());
    }

    public function test_audit_failure_rolls_back_moderation_and_cafe_rating_reconciliation(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $owner = User::factory()->create(['role' => 'owner']);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['rating' => 5.0, 'reviews_count' => 1]);
        $reviewId = $this->review($cafe, $visitor, 'Public review content', 5);
        $failAuditWrite = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$failAuditWrite): void {
            if ($failAuditWrite && str_starts_with(strtolower(ltrim($query)), 'insert') && str_contains($query, 'platform_audit_logs')) {
                throw new \RuntimeException('Simulated audit write failure.');
            }
        });

        try {
            $this->actingAsAdmin($admin)->patch(route('admin.reviews.hide', $reviewId), ['reason_code' => 'spam', 'current_password' => 'password'])->assertServerError();
        } finally {
            $failAuditWrite = false;
        }

        $this->assertNull(DB::table('reviews')->where('id', $reviewId)->value('admin_hidden_at'));
        $this->assertSame(1, DB::table('cafes')->where('id', $cafe->id)->value('reviews_count'));
        $this->assertSame(0, DB::table('platform_audit_logs')->where('target_id', (string) $reviewId)->count());
    }

    private function review(Cafe $cafe, User $visitor, string $content, int $rating, mixed $heldAt = null): int
    {
        return DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id, 'user_id' => $visitor->id, 'rating' => $rating,
            'content' => $content, 'verified' => true, 'helpful_count' => 0,
            'published_at' => now(), 'moderation_pending_at' => $heldAt,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

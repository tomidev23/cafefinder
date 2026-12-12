<?php

namespace Tests\Feature;

use App\Enums\CafePromotionStatus;
use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanFeature;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\Admin\PlatformAdminActions;
use App\Services\CafePromotionService;
use App\Services\CafePromotionSlotResolver;
use App\Services\SubscriptionLifecycle;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CafePromotionManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SubscriptionPlanCatalogSeeder::class);
    }

    public function test_owner_can_create_and_edit_only_a_draft_for_their_cafe(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $menuId = $this->menu($cafe);

        $created = $this->actingAs($owner)->postJson(route('owner.promotions.store'), [
            'title' => 'Menu musim hujan',
            'description' => 'Cerita menu baru.',
            'destination_menu_item_id' => $menuId,
            'cafe_id' => 999999,
            'created_by' => 999999,
            'status' => 'active',
            'media_path' => 'https://example.invalid/promo.svg',
            'activated_at' => now()->toISOString(),
        ])->assertCreated()->assertJsonPath('data.status', 'draft');

        $promotionId = (int) $created->json('data.id');
        $this->patchJson(route('owner.promotions.update', $promotionId), [
            'title' => 'Menu musim hujan spesial',
            'description' => 'Deskripsi diperbarui.',
        ])->assertOk();

        $this->assertDatabaseHas('cafe_promotions', [
            'id' => $promotionId,
            'cafe_id' => $cafe->id,
            'created_by' => $owner->id,
            'title' => 'Menu musim hujan spesial',
            'media_path' => null,
            'status' => CafePromotionStatus::DRAFT->value,
            'activated_at' => null,
        ]);
        $this->assertDatabaseHas('platform_audit_logs', [
            'target_type' => 'cafe_promotion',
            'target_id' => (string) $promotionId,
            'action' => 'promotion.created',
        ]);
    }

    public function test_promotion_routes_reject_guests_cashiers_visitors_and_cross_cafe_owners(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $promotion = CafePromotion::factory()->create([
            'cafe_id' => $cafe->id,
            'created_by' => $owner->id,
            'status' => CafePromotionStatus::DRAFT,
        ]);

        $this->getJson(route('owner.promotions.index'))->assertUnauthorized();

        $visitor = User::factory()->create(['role' => 'visitor']);
        $this->actingAs($visitor)->getJson(route('owner.promotions.index'))->assertForbidden();

        $cashier = User::factory()->create(['role' => 'cashier', 'cafe_id' => $cafe->id]);
        $this->actingAs($cashier)->getJson(route('owner.promotions.index'))->assertUnauthorized();

        [$otherOwner] = $this->ownerCafe();
        $this->actingAs($otherOwner)->getJson(route('owner.promotions.show', $promotion))->assertForbidden();
        $this->patchJson(route('owner.promotions.update', $promotion), ['title' => 'Tidak boleh'])->assertForbidden();
    }

    public function test_cross_cafe_or_archived_menu_destination_is_rejected(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        [, $otherCafe] = $this->ownerCafe();
        $otherMenuId = $this->menu($otherCafe);

        $this->actingAs($owner)->postJson(route('owner.promotions.store'), [
            'title' => 'Tujuan lintas gerai',
            'destination_menu_item_id' => $otherMenuId,
        ])->assertUnprocessable();

        $archivedMenu = $this->menu($cafe, ['archived_at' => now()]);
        $this->postJson(route('owner.promotions.store'), [
            'title' => 'Tujuan arsip',
            'destination_menu_item_id' => $archivedMenu,
        ])->assertUnprocessable();
        $this->assertDatabaseCount('cafe_promotions', 0);

        $outOfStockMenu = $this->menu($cafe, ['in_stock' => false]);
        $this->postJson(route('owner.promotions.store'), [
            'title' => 'Tujuan tidak tersedia',
            'destination_menu_item_id' => $outOfStockMenu,
        ])->assertUnprocessable();
    }

    public function test_starter_growth_and_pro_slot_limits_are_resolved_from_catalog(): void
    {
        $this->enablePromotionalRollout();
        [$starterOwner, $starterCafe] = $this->ownerCafe();
        $this->paidSubscription($starterCafe, 'starter');
        $starter = $this->createDraft($starterCafe, $starterOwner, 'Starter promo');

        try {
            app(CafePromotionService::class)->activate($starter, $starterOwner);
            $this->fail('Starter must have zero promotional slots.');
        } catch (ValidationException) {
            $this->assertSame(CafePromotionStatus::DRAFT, $starter->fresh()->status);
        }

        [$growthOwner, $growthCafe] = $this->ownerCafe();
        $this->paidSubscription($growthCafe, 'growth');
        $growthPromotions = [
            $this->createDraft($growthCafe, $growthOwner, 'Growth one'),
            $this->createDraft($growthCafe, $growthOwner, 'Growth two'),
        ];
        app(CafePromotionService::class)->activate($growthPromotions[0], $growthOwner);
        try {
            app(CafePromotionService::class)->activate($growthPromotions[1], $growthOwner);
            $this->fail('Growth must be limited to one active slot.');
        } catch (ValidationException) {
            $this->assertSame(CafePromotionStatus::DRAFT, $growthPromotions[1]->fresh()->status);
        }

        [$proOwner, $proCafe] = $this->ownerCafe();
        $this->paidSubscription($proCafe, 'pro');
        $proPromotions = [];
        for ($index = 1; $index <= 4; $index++) {
            $proPromotions[] = $this->createDraft($proCafe, $proOwner, 'Pro '.$index);
        }
        foreach (array_slice($proPromotions, 0, 3) as $promotion) {
            app(CafePromotionService::class)->activate($promotion, $proOwner);
        }
        try {
            app(CafePromotionService::class)->activate($proPromotions[3], $proOwner);
            $this->fail('Pro must be limited to three active slots.');
        } catch (ValidationException) {
            $this->assertSame(3, CafePromotion::query()->where('cafe_id', $proCafe->id)
                ->where('status', CafePromotionStatus::ACTIVE->value)->count());
        }
    }

    public function test_trial_grace_pending_and_expired_statuses_resolve_promotional_slots_safely(): void
    {
        $this->enablePromotionalRollout();
        config([
            'subscriptions.trial_rollout_enabled' => true,
            'subscriptions.growth_trial_benefits_enabled' => true,
        ]);

        [, $trialCafe] = $this->ownerCafe();
        Subscription::factory()->for($trialCafe)->for($this->priceFor('growth'), 'price')->create([
            'status' => SubscriptionStatus::TRIALING,
            'trial_starts_at' => now()->subDay(),
            'trial_ends_at' => now()->addDays(13),
        ]);
        $trialEligibility = app(CafePromotionSlotResolver::class)->forCafe($trialCafe);
        $this->assertTrue($trialEligibility['eligible']);
        $this->assertSame(1, $trialEligibility['limit']);
        $this->assertSame('trialing', $trialEligibility['status']);

        [, $graceCafe] = $this->ownerCafe();
        $grace = Subscription::factory()->for($graceCafe)->for($this->priceFor('pro'), 'price')->create([
            'status' => SubscriptionStatus::PAST_DUE,
            'current_period_starts_at' => now()->subMonth(),
            'current_period_ends_at' => now()->subDay(),
            'grace_period_ends_at' => now()->addDays(6),
        ]);
        $graceEligibility = app(CafePromotionSlotResolver::class)->forCafe($graceCafe);
        $this->assertTrue($graceEligibility['eligible']);
        $this->assertSame(3, $graceEligibility['limit']);
        $this->assertSame('past_due', $graceEligibility['status']);

        $grace->forceFill(['grace_period_ends_at' => now()->subSecond()])->save();
        $expiredEligibility = app(CafePromotionSlotResolver::class)->forCafe($graceCafe->fresh());
        $this->assertFalse($expiredEligibility['eligible']);
        $this->assertSame(0, $expiredEligibility['limit']);

        [, $pendingCafe] = $this->ownerCafe();
        Subscription::factory()->for($pendingCafe)->for($this->priceFor('growth'), 'price')->create([
            'status' => SubscriptionStatus::PENDING_PAYMENT,
        ]);
        $pendingEligibility = app(CafePromotionSlotResolver::class)->forCafe($pendingCafe);
        $this->assertFalse($pendingEligibility['eligible']);
        $this->assertSame(0, $pendingEligibility['limit']);
    }

    public function test_subscription_expiration_pauses_promotions_in_the_lifecycle_transaction(): void
    {
        $this->enablePromotionalRollout();
        [$owner, $cafe] = $this->ownerCafe();
        $subscription = $this->paidSubscription($cafe, 'pro');
        $promotion = $this->createDraft($cafe, $owner, 'Expiration reconciliation');
        app(CafePromotionService::class)->activate($promotion, $owner);
        $subscription->forceFill([
            'status' => SubscriptionStatus::PAST_DUE,
            'current_period_ends_at' => now()->subDays(8),
            'grace_period_ends_at' => now()->subSecond(),
        ])->save();

        $this->assertSame(1, app(SubscriptionLifecycle::class)->processSubscription((int) $subscription->id));

        $this->assertSame(SubscriptionStatus::EXPIRED, $subscription->fresh()->status);
        $this->assertSame(CafePromotionStatus::PAUSED, $promotion->fresh()->status);
        $this->assertSame('subscription_required', $promotion->fresh()->pause_reason_code);
        $this->assertDatabaseHas('platform_audit_logs', [
            'target_type' => 'cafe_promotion',
            'target_id' => (string) $promotion->id,
            'action' => 'promotion.paused',
        ]);
    }

    public function test_scheduler_checks_all_menu_destinations_with_one_query_per_cafe(): void
    {
        $this->enablePromotionalRollout();
        [$owner, $cafe] = $this->ownerCafe();
        $this->paidSubscription($cafe, 'pro');

        foreach (['Menu A', 'Menu B', 'Menu C'] as $name) {
            $menuId = $this->menu($cafe, ['name' => $name]);
            $promotion = app(CafePromotionService::class)->createDraft($cafe, $owner, [
                'title' => 'Promosi '.$name,
                'destination_menu_item_id' => $menuId,
                'starts_at' => now()->subMinute()->toISOString(),
                'ends_at' => now()->addDays(2)->toISOString(),
            ]);
            app(CafePromotionService::class)->activate($promotion, $owner);
        }

        $menuQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$menuQueries): void {
            if (str_contains(strtolower($query->sql), 'menu_items')
                && preg_match('/^\s*select\b/i', $query->sql) === 1) {
                $menuQueries++;
            }
        });

        app(CafePromotionService::class)->reconcileCafe((int) $cafe->id);

        $this->assertSame(1, $menuQueries);
        $this->assertSame(3, CafePromotion::query()->where('cafe_id', $cafe->id)
            ->where('status', CafePromotionStatus::ACTIVE->value)->count());
    }

    public function test_feature_flag_disabled_keeps_promotions_private_and_blocks_activation(): void
    {
        $this->enablePromotionalRollout();
        [$owner, $cafe] = $this->ownerCafe();
        $this->paidSubscription($cafe, 'pro');
        $promotion = $this->createDraft($cafe, $owner, 'Private draft');
        config(['subscriptions.features.promotional_slots' => false]);

        try {
            app(CafePromotionService::class)->activate($promotion, $owner);
            $this->fail('Promotional rollout is disabled by default.');
        } catch (ValidationException) {
            $this->get('/')->assertOk()->assertInertia(fn ($page) => $page->where('homeData.promotionalPlacements', []));
            $this->assertSame(CafePromotionStatus::DRAFT, $promotion->fresh()->status);
        }
    }

    public function test_audit_failure_rolls_back_the_promotion_status_transition(): void
    {
        $this->enablePromotionalRollout();
        [$owner, $cafe] = $this->ownerCafe();
        $this->paidSubscription($cafe, 'growth');
        $promotion = $this->createDraft($cafe, $owner, 'Audit harus atomik');

        PlatformAuditLog::creating(function (PlatformAuditLog $audit): void {
            if ($audit->action === 'promotion.activated') {
                throw new \RuntimeException('Audit storage unavailable.');
            }
        });

        try {
            app(CafePromotionService::class)->activate($promotion, $owner);
            $this->fail('A failed audit insert must roll back the promotion transition.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Audit storage unavailable.', $exception->getMessage());
            $this->assertSame(CafePromotionStatus::DRAFT, $promotion->fresh()->status);
            $this->assertDatabaseMissing('platform_audit_logs', [
                'target_type' => 'cafe_promotion',
                'target_id' => (string) $promotion->id,
                'action' => 'promotion.activated',
            ]);
        } finally {
            PlatformAuditLog::flushEventListeners();
        }
    }

    public function test_scheduled_promotion_is_revalidated_at_start_and_expired_records_are_ended(): void
    {
        $this->enablePromotionalRollout();
        [$owner, $cafe] = $this->ownerCafe();
        $this->paidSubscription($cafe, 'growth');
        $service = app(CafePromotionService::class);
        $scheduled = $service->createDraft($cafe, $owner, [
            'title' => 'Nanti mulai',
            'starts_at' => now()->addMinute()->toISOString(),
            'ends_at' => now()->addDay()->toISOString(),
        ]);
        $service->schedule($scheduled, $owner);
        $this->assertSame(CafePromotionStatus::SCHEDULED, $scheduled->fresh()->status);

        $active = $this->createDraft($cafe, $owner, 'Sudah aktif');
        $service->activate($active, $owner);
        $this->travelTo(now()->addMinutes(2));
        $service->reconcileCafe((int) $cafe->id);

        $this->assertSame(CafePromotionStatus::ACTIVE, $active->fresh()->status);
        $this->assertSame(CafePromotionStatus::PAUSED, $scheduled->fresh()->status);
        $this->assertSame('slot_limit', $scheduled->fresh()->pause_reason_code);

        $this->travelTo($active->fresh()->ends_at);
        $service->reconcileCafe((int) $cafe->id);
        $this->assertSame(CafePromotionStatus::ENDED, $active->fresh()->status);
    }

    public function test_downgrade_reconciliation_keeps_earliest_activation_and_never_auto_resumes(): void
    {
        $this->enablePromotionalRollout();
        [$owner, $cafe] = $this->ownerCafe();
        $subscription = $this->paidSubscription($cafe, 'pro');
        $service = app(CafePromotionService::class);
        $promotions = [];
        foreach ([1, 2, 3] as $index) {
            $promotions[] = $this->createDraft($cafe, $owner, 'Retention '.$index);
            app(CafePromotionService::class)->activate($promotions[array_key_last($promotions)], $owner);
            $promotions[array_key_last($promotions)]->forceFill(['activated_at' => now()->addSeconds($index)])->save();
        }

        $growthPriceId = (int) $this->priceFor('growth')->id;
        DB::transaction(function () use ($subscription, $growthPriceId): void {
            $subscription->forceFill([
                'scheduled_subscription_plan_price_id' => $growthPriceId,
                'scheduled_plan_change_at' => now(),
            ])->save();
            $subscription->applyVerifiedScheduledPrice($growthPriceId);
        });
        $service->reconcileCafe((int) $cafe->id);

        $this->assertSame(CafePromotionStatus::ACTIVE, $promotions[0]->fresh()->status);
        $this->assertSame(CafePromotionStatus::PAUSED, $promotions[1]->fresh()->status);
        $this->assertSame(CafePromotionStatus::PAUSED, $promotions[2]->fresh()->status);
        $this->assertSame('slot_limit', $promotions[1]->fresh()->pause_reason_code);

        $proPriceId = (int) $this->priceFor('pro')->id;
        DB::transaction(function () use ($subscription, $proPriceId): void {
            $subscription->forceFill([
                'scheduled_subscription_plan_price_id' => $proPriceId,
                'scheduled_plan_change_at' => now(),
            ])->save();
            $subscription->applyVerifiedScheduledPrice($proPriceId);
        });
        $service->reconcileCafe((int) $cafe->id);
        $this->assertSame(CafePromotionStatus::PAUSED, $promotions[1]->fresh()->status);
        $this->assertSame(CafePromotionStatus::PAUSED, $promotions[2]->fresh()->status);
    }

    public function test_early_renewal_schedule_does_not_apply_lower_quota_before_effective_period(): void
    {
        $this->enablePromotionalRollout();
        [$owner, $cafe] = $this->ownerCafe();
        $subscription = $this->paidSubscription($cafe, 'pro');
        $promotions = [];
        foreach ([1, 2, 3] as $index) {
            $promotions[] = $this->createDraft($cafe, $owner, 'Current period '.$index);
            app(CafePromotionService::class)->activate($promotions[$index - 1], $owner);
        }
        $subscription->forceFill([
            'scheduled_subscription_plan_price_id' => $this->priceFor('growth')->id,
            'scheduled_plan_change_at' => now()->addDays(3),
        ])->save();

        app(CafePromotionService::class)->reconcileCafe((int) $cafe->id);
        $this->assertSame(3, collect($promotions)->filter(fn (CafePromotion $promotion): bool => $promotion->fresh()->status === CafePromotionStatus::ACTIVE)->count());
    }

    public function test_archived_cafe_or_inactive_owner_loses_public_placement_and_admin_hook_pauses_history(): void
    {
        $this->enablePromotionalRollout();
        [$owner, $cafe] = $this->ownerCafe();
        $this->paidSubscription($cafe, 'growth');
        $promotion = $this->createDraft($cafe, $owner, 'Gerai terpilih');
        app(CafePromotionService::class)->activate($promotion, $owner);

        $cafe->forceFill(['archived_at' => now()])->save();
        $this->get('/')->assertOk()->assertInertia(fn ($page) => $page->where('homeData.promotionalPlacements', []));
        app(CafePromotionService::class)->pauseCafe($cafe, 'cafe_ineligible', $owner);

        $this->assertSame(CafePromotionStatus::PAUSED, $promotion->fresh()->status);
        $this->assertDatabaseHas('cafe_promotions', ['id' => $promotion->id, 'title' => 'Gerai terpilih']);
        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $owner->id,
            'action' => 'promotion.paused',
            'target_id' => (string) $promotion->id,
        ]);
    }

    public function test_promotional_placement_is_publicly_labeled_and_does_not_replace_organic_discovery(): void
    {
        $this->enablePromotionalRollout();
        [$owner, $cafe] = $this->ownerCafe(['slug' => 'promotion-cafe']);
        $this->paidSubscription($cafe, 'growth');
        $menuId = $this->menu($cafe);
        DB::table('menu_items')->where('id', $menuId)->update(['name' => 'Cold Brew Promosi']);
        $promotion = app(CafePromotionService::class)->createDraft($cafe, $owner, [
            'title' => 'Cold brew pilihan',
            'description' => 'Menu kopi dari gerai.',
            'destination_menu_item_id' => $menuId,
            'starts_at' => now()->subMinute()->toISOString(),
            'ends_at' => now()->addDay()->toISOString(),
        ]);
        app(CafePromotionService::class)->activate($promotion, $owner);

        $this->get('/')->assertOk()->assertInertia(fn ($page) => $page
            ->where('homeData.promotionalPlacements.0.title', 'Cold brew pilihan')
            ->where('homeData.promotionalPlacements.0.label', 'Promosi berbayar')
            ->where('homeData.promotionalPlacements.0.menuName', 'Cold Brew Promosi')
            ->where('homeData.promotionalPlacements.0.destination', '/dashboard/visitor?tab=orders&cafe=promotion-cafe&menu='.$menuId)
            ->has('homeData.cafes', 1));

        $cafe->forceFill(['suspended_at' => now()])->save();
        $this->get('/')->assertOk()->assertInertia(fn ($page) => $page->where('homeData.promotionalPlacements', []));
    }

    public function test_administrative_suspension_and_owner_deactivation_pause_promotions_without_auto_resume(): void
    {
        $this->enablePromotionalRollout();
        [$owner, $cafe] = $this->ownerCafe();
        $this->paidSubscription($cafe, 'growth');
        $promotion = $this->createDraft($cafe, $owner, 'Retain me');
        $service = app(CafePromotionService::class);
        $service->activate($promotion, $owner);
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'deactivated_at' => null]);
        $actions = app(PlatformAdminActions::class);

        $actions->suspendCafe($admin, (int) $cafe->id, 'operational_review');
        $this->assertSame(CafePromotionStatus::PAUSED, $promotion->fresh()->status);
        $actions->unsuspendCafe($admin, (int) $cafe->id, 'operational_review');
        $this->assertSame(CafePromotionStatus::PAUSED, $promotion->fresh()->status);

        $service->resume($promotion->fresh(), $owner);
        $actions->setUserActive($admin, (int) $owner->id, false, 'operational_review');
        $this->assertSame(CafePromotionStatus::PAUSED, $promotion->fresh()->status);
        $this->assertSame('owner_inactive', $promotion->fresh()->pause_reason_code);
        $this->assertDatabaseHas('cafe_promotions', ['id' => $promotion->id, 'title' => 'Retain me']);
    }

    public function test_owner_archive_pauses_active_promotions_and_keeps_their_history(): void
    {
        $this->enablePromotionalRollout();
        [$owner, $cafe] = $this->ownerCafe();
        $this->paidSubscription($cafe, 'growth');
        $promotion = $this->createDraft($cafe, $owner, 'Arsip gerai');
        app(CafePromotionService::class)->activate($promotion, $owner);

        $this->actingAs($owner)->post(route('owner.cafe.archive'))->assertRedirect();

        $this->assertNotNull($cafe->fresh()->archived_at);
        $this->assertSame(CafePromotionStatus::PAUSED, $promotion->fresh()->status);
        $this->assertSame('cafe_ineligible', $promotion->fresh()->pause_reason_code);
        $this->assertDatabaseHas('cafe_promotions', [
            'id' => $promotion->id,
            'title' => 'Arsip gerai',
            'status' => CafePromotionStatus::PAUSED->value,
        ]);
    }

    public function test_menu_and_cafe_delete_are_restricted_and_creator_reference_is_retained_as_null(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $creator = User::factory()->create(['role' => 'owner']);
        $menuId = $this->menu($cafe);
        $promotion = CafePromotion::factory()->create([
            'cafe_id' => $cafe->id,
            'created_by' => $creator->id,
            'destination_menu_item_id' => $menuId,
        ]);

        try {
            DB::table('menu_items')->where('id', $menuId)->delete();
            $this->fail('Historical promotion destination must restrict menu deletion.');
        } catch (QueryException) {
            $this->assertDatabaseHas('cafe_promotions', ['id' => $promotion->id]);
        }

        try {
            $cafe->delete();
            $this->fail('Historical cafe promotions must restrict cafe deletion.');
        } catch (QueryException) {
            $this->assertDatabaseHas('cafe_promotions', ['id' => $promotion->id]);
        }

        $creator->delete();
        $this->assertDatabaseHas('cafe_promotions', ['id' => $promotion->id, 'created_by' => null]);
    }

    public function test_migration_rollback_guard_refuses_to_drop_promotional_history(): void
    {
        CafePromotion::factory()->create();
        $migration = require database_path('migrations/2026_12_12_160105_create_cafe_promotions_table.php');

        try {
            $migration->down();
            $this->fail('The populated promotional table must not be dropped.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('historical records', $exception->getMessage());
            $this->assertDatabaseCount('cafe_promotions', 1);
        }
    }

    public function test_owner_list_is_paginated_private_and_does_not_offer_delete(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        CafePromotion::factory()->count(16)->create(['cafe_id' => $cafe->id, 'created_by' => $owner->id]);

        $this->actingAs($owner)->getJson(route('owner.promotions.index', ['page' => 2]))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.pagination.currentPage', 2)
            ->assertJsonPath('data.pagination.total', 16)
            ->assertJsonCount(1, 'data.data');
        $this->deleteJson(route('owner.promotions.show', 1))->assertMethodNotAllowed();
    }

    /** @return array{User, Cafe} */
    private function ownerCafe(array $cafeAttributes = [], array $userAttributes = []): array
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'email_verified_at' => now(),
            'deactivated_at' => null,
            ...$userAttributes,
        ]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create([
            'verification_status' => 'approved',
            'archived_at' => null,
            'suspended_at' => null,
            'is_open' => true,
            ...$cafeAttributes,
        ]);

        return [$owner, $cafe];
    }

    private function menu(Cafe $cafe, array $attributes = []): int
    {
        return (int) DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id,
            'category_id' => null,
            'name' => 'Menu promosi',
            'description' => null,
            'price' => '15000.00',
            'promo_price' => null,
            'hpp' => null,
            'image' => null,
            'in_stock' => true,
            'barista_recommendation' => false,
            'serving_temperature' => 'hot',
            'created_at' => now(),
            'updated_at' => now(),
            ...$attributes,
        ]);
    }

    private function enablePromotionalRollout(): void
    {
        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.promotional_slots' => true,
        ]);
    }

    private function paidSubscription(Cafe $cafe, string $planSlug): Subscription
    {
        return Subscription::factory()->for($cafe)->for($this->priceFor($planSlug), 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subDay(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
    }

    private function priceFor(string $slug): SubscriptionPlanPrice
    {
        $plan = SubscriptionPlan::query()->where('slug', $slug)->firstOrFail();
        SubscriptionPlanFeature::query()->where('subscription_plan_id', $plan->id)
            ->where('feature_code', SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value)
            ->update(['is_implemented' => true]);

        return SubscriptionPlanPrice::query()->where('subscription_plan_id', $plan->id)
            ->where('billing_interval', 'monthly')->firstOrFail();
    }

    private function createDraft(Cafe $cafe, User $owner, string $title): CafePromotion
    {
        return app(CafePromotionService::class)->createDraft($cafe, $owner, [
            'title' => $title,
            'starts_at' => now()->subMinute()->toISOString(),
            'ends_at' => now()->addDays(2)->toISOString(),
        ]);
    }
}

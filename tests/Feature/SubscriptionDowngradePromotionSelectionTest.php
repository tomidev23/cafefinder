<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\Subscription;
use App\Models\SubscriptionDowngradePromotionSelection;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanFeature;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\CafePromotionService;
use App\Services\SubscriptionDowngradePromotionSelectionService;
use App\Services\SubscriptionLifecycle;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SubscriptionDowngradePromotionSelectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.promotional_slots' => true,
        ]);
    }

    public function test_owner_selection_is_persistent_idempotent_replaceable_and_clearable(): void
    {
        [$owner, $cafe, $subscription, $promotions] = $this->proCafeWithPromotions();
        $scheduled = app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'growth', BillingInterval::MONTHLY);
        $scheduleKey = $scheduled->scheduled_plan_change_key;
        $this->assertIsString($scheduleKey);

        $response = $this->actingAs($owner)->getJson(route('owner.subscription.downgrade.promotions.show'))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.scheduleKey', $scheduleKey)
            ->assertJsonPath('data.currentPlan', 'pro')
            ->assertJsonPath('data.targetPlan', 'growth')
            ->assertJsonPath('data.currentSlotLimit', 3)
            ->assertJsonPath('data.targetSlotLimit', 1);
        $this->assertSame(3, count($response->json('data.candidates')));

        $this->putJson(route('owner.subscription.downgrade.promotions.update'), [
            'schedule_key' => $scheduleKey,
            'promotion_ids' => [$promotions[1]->id],
        ])->assertOk()->assertJsonPath('data.selectedPromotionIds', [$promotions[1]->id]);

        $this->assertDatabaseHas('subscription_downgrade_promotion_selections', [
            'subscription_id' => $subscription->id,
            'schedule_key' => $scheduleKey,
            'cafe_promotion_id' => $promotions[1]->id,
            'selected_by' => $owner->id,
            'deselected_at' => null,
        ]);
        $this->assertSame(3, CafePromotion::query()->where('cafe_id', $cafe->id)->where('status', 'active')->count());

        $auditCount = DB::table('platform_audit_logs')->where('action', 'subscription.downgrade.promotion_selection_created')->count();
        $this->putJson(route('owner.subscription.downgrade.promotions.update'), [
            'schedule_key' => $scheduleKey,
            'promotion_ids' => [$promotions[1]->id],
        ])->assertOk();
        $this->assertSame(1, SubscriptionDowngradePromotionSelection::query()->count());
        $this->assertSame($auditCount, DB::table('platform_audit_logs')->where('action', 'subscription.downgrade.promotion_selection_created')->count());

        $this->putJson(route('owner.subscription.downgrade.promotions.update'), [
            'schedule_key' => $scheduleKey,
            'promotion_ids' => [$promotions[2]->id],
        ])->assertOk()->assertJsonPath('data.selectedPromotionIds', [$promotions[2]->id]);
        $this->assertDatabaseHas('subscription_downgrade_promotion_selections', [
            'subscription_id' => $subscription->id,
            'schedule_key' => $scheduleKey,
            'cafe_promotion_id' => $promotions[1]->id,
        ]);
        $this->assertNotNull(SubscriptionDowngradePromotionSelection::query()
            ->where('cafe_promotion_id', $promotions[1]->id)->value('deselected_at'));

        $this->deleteJson(route('owner.subscription.downgrade.promotions.destroy'), [
            'schedule_key' => $scheduleKey,
        ])->assertOk()->assertJsonPath('data.selectedPromotionIds', []);

        $selection = app(SubscriptionDowngradePromotionSelectionService::class)
            ->saveSelection($owner, $scheduleKey, [(int) $promotions[1]->id]);
        $this->assertSame([$promotions[1]->id], $selection['selectedPromotionIds']);
        $this->assertSame(2, SubscriptionDowngradePromotionSelection::query()->count());
        $this->assertNull(SubscriptionDowngradePromotionSelection::query()
            ->where('cafe_promotion_id', $promotions[1]->id)->value('deselected_at'));
        $this->assertSame(2, SubscriptionDowngradePromotionSelection::query()->count());
        $this->assertSame(1, SubscriptionDowngradePromotionSelection::query()->whereNotNull('deselected_at')->count());
    }

    public function test_schedule_replacement_invalidates_old_selection_and_rejects_stale_or_cross_cafe_requests(): void
    {
        [$owner, , $subscription, $promotions] = $this->proCafeWithPromotions();
        [$otherOwner, , , $otherPromotions] = $this->proCafeWithPromotions();
        $lifecycle = app(SubscriptionLifecycle::class);
        $firstSchedule = $lifecycle->scheduleDowngrade($owner, 'growth', BillingInterval::MONTHLY);

        $this->actingAs($owner)->putJson(route('owner.subscription.downgrade.promotions.update'), [
            'schedule_key' => $firstSchedule->scheduled_plan_change_key,
            'promotion_ids' => [$promotions[0]->id],
        ])->assertOk();

        $this->putJson(route('owner.subscription.downgrade.promotions.update'), [
            'schedule_key' => $firstSchedule->scheduled_plan_change_key,
            'promotion_ids' => [$otherPromotions[0]->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('promotion_ids');

        $replacement = $lifecycle->scheduleDowngrade($owner, 'starter', BillingInterval::MONTHLY);
        $this->assertNotSame($firstSchedule->scheduled_plan_change_key, $replacement->scheduled_plan_change_key);
        $this->assertNotNull(SubscriptionDowngradePromotionSelection::query()
            ->where('subscription_id', $subscription->id)->value('deselected_at'));

        $this->deleteJson(route('owner.subscription.downgrade.promotions.destroy'), [
            'schedule_key' => $firstSchedule->scheduled_plan_change_key,
        ])->assertStatus(409);

        $this->actingAs($otherOwner)->getJson(route('owner.subscription.downgrade.promotions.show'))
            ->assertOk()->assertJsonPath('data.scheduleKey', $otherOwner->ownedCafe->subscription->scheduled_plan_change_key);
    }

    public function test_non_owners_cannot_read_or_write_downgrade_selections(): void
    {
        [$owner, , , $promotions] = $this->proCafeWithPromotions();
        $subscription = app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'growth', BillingInterval::MONTHLY);

        $this->getJson(route('owner.subscription.downgrade.promotions.show'))->assertUnauthorized();

        $visitor = User::factory()->create(['role' => 'visitor']);
        $this->actingAs($visitor)->getJson(route('owner.subscription.downgrade.promotions.show'))->assertForbidden();
        $this->putJson(route('owner.subscription.downgrade.promotions.update'), [
            'schedule_key' => $subscription->scheduled_plan_change_key,
            'promotion_ids' => [$promotions[0]->id],
        ])->assertForbidden();
    }

    public function test_owner_cannot_select_more_promotions_than_the_target_plan_limit(): void
    {
        [$owner, , , $promotions] = $this->proCafeWithPromotions();
        $subscription = app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'growth', BillingInterval::MONTHLY);

        $this->actingAs($owner)->putJson(route('owner.subscription.downgrade.promotions.update'), [
            'schedule_key' => $subscription->scheduled_plan_change_key,
            'promotion_ids' => [$promotions[0]->id, $promotions[1]->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('promotion_ids');

        $this->assertDatabaseCount('subscription_downgrade_promotion_selections', 0);
        $this->assertSame(3, CafePromotion::query()->where('cafe_id', $subscription->cafe_id)->where('status', 'active')->count());
    }

    public function test_selection_and_audit_are_atomic(): void
    {
        [$owner, , , $promotions] = $this->proCafeWithPromotions();
        $subscription = app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'growth', BillingInterval::MONTHLY);
        $connection = DB::connection();
        $connection->beforeExecuting(function (string $query): void {
            if (str_starts_with(strtolower(ltrim($query)), 'insert')
                && str_contains(strtolower($query), 'platform_audit_logs')) {
                throw new \RuntimeException('Simulated downgrade-selection audit failure.');
            }
        });

        try {
            app(SubscriptionDowngradePromotionSelectionService::class)
                ->saveSelection($owner, (string) $subscription->scheduled_plan_change_key, [(int) $promotions[0]->id]);
            $this->fail('A failed audit insert must roll back the selection write.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated downgrade-selection audit failure.', $exception->getMessage());
            $this->assertDatabaseCount('subscription_downgrade_promotion_selections', 0);
            $this->assertDatabaseMissing('platform_audit_logs', [
                'action' => 'subscription.downgrade.promotion_selection_created',
            ]);
        }
    }

    /** @return array{User, Cafe, Subscription, list<CafePromotion>} */
    private function proCafeWithPromotions(): array
    {
        $owner = User::factory()->create([
            'role' => 'owner', 'email_verified_at' => now(), 'deactivated_at' => null,
        ]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create([
            'verification_status' => 'approved', 'archived_at' => null,
            'suspended_at' => null, 'is_open' => true,
        ]);
        $pro = SubscriptionPlan::query()->where('slug', 'pro')->firstOrFail();
        SubscriptionPlanFeature::query()->where('subscription_plan_id', $pro->id)
            ->where('feature_code', SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value)
            ->update(['is_implemented' => true]);
        $price = SubscriptionPlanPrice::query()->where('subscription_plan_id', $pro->id)
            ->where('billing_interval', BillingInterval::MONTHLY->value)->firstOrFail();
        $subscription = Subscription::factory()->for($cafe)->for($price, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subMonthNoOverflow(),
            'current_period_ends_at' => now()->addDays(10),
            'billing_anchor_day' => now()->day,
        ]);

        $promotions = [];
        foreach (['Pertama', 'Kedua', 'Ketiga'] as $title) {
            $promotion = app(CafePromotionService::class)->createDraft($cafe, $owner, [
                'title' => 'Promosi '.$title,
                'starts_at' => now()->subMinute()->toISOString(),
                'ends_at' => now()->addDays(10)->toISOString(),
            ]);
            $promotions[] = app(CafePromotionService::class)->activate($promotion, $owner);
        }

        return [$owner, $cafe, $subscription, $promotions];
    }
}

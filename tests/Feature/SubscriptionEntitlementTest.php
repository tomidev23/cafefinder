<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanFeature;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\SubscriptionEntitlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionEntitlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_subscription_grants_only_enabled_catalog_features_until_its_effective_end(): void
    {
        $this->enableEntitlementRollouts();
        $this->travelTo(now()->utc());
        [$cafe, $subscription] = $this->subscription('growth', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->subDay(),
            'current_period_ends_at' => now()->addDay(),
        ], [
            SubscriptionFeatureCode::HOMEPAGE_SPOTLIGHT->value => [true, true],
            SubscriptionFeatureCode::MONTHLY_INSIGHTS->value => [true, true],
            SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value => [1, false],
        ]);

        $resolved = app(SubscriptionEntitlementService::class)->forCafe($cafe);

        $this->assertSame($subscription->id, $resolved['subscriptionId']);
        $this->assertSame('growth', $resolved['plan']);
        $this->assertSame('active', $resolved['status']);
        $this->assertTrue($resolved['features'][SubscriptionFeatureCode::HOMEPAGE_SPOTLIGHT->value]);
        $this->assertTrue($resolved['features'][SubscriptionFeatureCode::MONTHLY_INSIGHTS->value]);
        $this->assertArrayNotHasKey(SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value, $resolved['features']);
    }

    public function test_entitlement_rollout_disabled_does_not_grant_premium_access(): void
    {
        $this->enableEntitlementRollouts();
        config(['subscriptions.entitlements_enabled' => false]);
        [$cafe] = $this->subscription('pro', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->subDay(),
            'current_period_ends_at' => now()->addDay(),
        ], [SubscriptionFeatureCode::SEARCH_PRIORITY->value => [true, true]]);

        $this->assertSame([], app(SubscriptionEntitlementService::class)->forCafe($cafe)['features']);
    }

    public function test_active_subscription_uses_grace_entitlement_only_before_exact_grace_boundary(): void
    {
        $this->enableEntitlementRollouts();
        $this->travelTo(now()->utc());
        [$cafe] = $this->subscription('growth', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->subMonth(),
            'current_period_ends_at' => now()->subDays(3),
            'grace_period_ends_at' => now()->addDays(4),
        ], [SubscriptionFeatureCode::MONTHLY_INSIGHTS->value => [true, true]]);
        $service = app(SubscriptionEntitlementService::class);

        $this->assertSame('past_due', $service->forCafe($cafe)['status']);
        $this->assertTrue($service->allows($cafe, SubscriptionFeatureCode::MONTHLY_INSIGHTS));

        $this->travelTo(now()->addDays(4));

        $this->assertFalse($service->allows($cafe, SubscriptionFeatureCode::MONTHLY_INSIGHTS));
    }

    public function test_trial_gets_growth_features_but_not_pro_features_and_requires_both_rollout_flags(): void
    {
        $this->enableEntitlementRollouts();
        [$cafe] = $this->subscription('growth', SubscriptionStatus::TRIALING, [
            'trial_starts_at' => now()->subDay(),
            'trial_ends_at' => now()->addDay(),
        ], [
            SubscriptionFeatureCode::HOMEPAGE_SPOTLIGHT->value => [true, true],
            SubscriptionFeatureCode::MONTHLY_INSIGHTS->value => [true, true],
            SubscriptionFeatureCode::SEARCH_PRIORITY->value => [true, true],
        ]);
        config(['subscriptions.trial_rollout_enabled' => false, 'subscriptions.growth_trial_benefits_enabled' => false]);
        $service = app(SubscriptionEntitlementService::class);

        $this->assertSame([], $service->forCafe($cafe)['features']);

        config(['subscriptions.trial_rollout_enabled' => true, 'subscriptions.growth_trial_benefits_enabled' => true]);

        $resolution = $service->forCafe($cafe);
        $this->assertTrue($resolution['features'][SubscriptionFeatureCode::HOMEPAGE_SPOTLIGHT->value]);
        $this->assertTrue($resolution['features'][SubscriptionFeatureCode::MONTHLY_INSIGHTS->value]);
        $this->assertFalse($resolution['features'][SubscriptionFeatureCode::SEARCH_PRIORITY->value]);
    }

    public function test_pending_payment_and_expired_period_do_not_receive_premium_features(): void
    {
        $this->enableEntitlementRollouts();
        [$pendingCafe] = $this->subscription('pro', SubscriptionStatus::PENDING_PAYMENT, [], [
            SubscriptionFeatureCode::SEARCH_PRIORITY->value => [true, true],
        ]);
        [$expiredCafe] = $this->subscription('pro', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->subDays(10),
            'current_period_ends_at' => now()->subDays(8),
            'grace_period_ends_at' => now()->subDay(),
        ], [SubscriptionFeatureCode::SEARCH_PRIORITY->value => [true, true]]);
        $service = app(SubscriptionEntitlementService::class);

        $this->assertSame([], $service->forCafe($pendingCafe)['features']);
        $this->assertSame([], $service->forCafe($expiredCafe)['features']);
    }

    public function test_cafe_without_subscription_has_no_entitlement_resolution(): void
    {
        $cafe = Cafe::factory()->create();

        $this->assertSame([], app(SubscriptionEntitlementService::class)->forCafe($cafe)['features']);
    }

    public function test_trial_eligibility_is_explicit_and_a_used_trial_cannot_be_repeated(): void
    {
        config([
            'subscriptions.trial_rollout_enabled' => true,
            'subscriptions.growth_trial_benefits_enabled' => true,
        ]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'email_verified_at' => now(),
            'deactivated_at' => null,
        ]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create([
            'verification_status' => 'approved',
            'archived_at' => null,
            'suspended_at' => null,
        ]);
        $service = app(SubscriptionEntitlementService::class);

        $this->assertSame(['eligible' => true, 'reason' => null], $service->trialEligibility($cafe, $owner));

        Subscription::factory()->for($cafe)->create([
            'status' => SubscriptionStatus::EXPIRED,
            'trial_starts_at' => now()->subDays(15),
            'trial_ends_at' => now()->subDay(),
        ]);

        $this->assertSame(
            ['eligible' => false, 'reason' => 'trial_already_used'],
            $service->trialEligibility($cafe, $owner),
        );
    }

    /** @param array<string, mixed> $subscriptionAttributes
     * @param  array<string, array{0: bool|int, 1: bool}>  $features
     * @return array{Cafe, Subscription}
     */
    private function subscription(string $planSlug, SubscriptionStatus $status, array $subscriptionAttributes, array $features): array
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'email_verified_at' => now(),
            'deactivated_at' => null,
        ]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create([
            'verification_status' => 'approved',
            'is_open' => true,
        ]);
        $plan = SubscriptionPlan::query()->where('slug', $planSlug)->first()
            ?? SubscriptionPlan::factory()->create(['slug' => $planSlug]);
        $price = SubscriptionPlanPrice::query()->firstOrCreate(
            [
                'subscription_plan_id' => $plan->id,
                'currency' => 'IDR',
                'billing_interval' => BillingInterval::MONTHLY,
                'version' => 1,
            ],
            ['amount' => 149000, 'effective_from' => now()->subYear(), 'is_available' => true],
        );
        foreach ($features as $code => [$value, $implemented]) {
            SubscriptionPlanFeature::query()->updateOrCreate(
                ['subscription_plan_id' => $plan->id, 'feature_code' => $code],
                ['feature_value' => $value, 'is_implemented' => $implemented],
            );
        }

        $subscription = Subscription::factory()->for($cafe)->for($price, 'price')->create([
            'status' => $status,
            ...$subscriptionAttributes,
        ]);

        return [$cafe, $subscription];
    }

    private function enableEntitlementRollouts(): void
    {
        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.homepage_spotlight' => true,
            'subscriptions.features.search_priority' => true,
            'subscriptions.features.owner_insights' => true,
        ]);
    }
}

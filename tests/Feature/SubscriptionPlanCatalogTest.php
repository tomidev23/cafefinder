<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class SubscriptionPlanCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_pricing_uses_backend_plan_and_versioned_price_catalog(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);

        $this->get(route('pricing'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Pricing')
                ->has('plans', 3)
                ->where('plans.0.slug', 'starter')
                ->where('plans.0.prices.monthly.amount', '149000')
                ->where('plans.0.prices.annual.amount', '1430400')
                ->where('plans.0.annualDiscountPercent', 20)
                ->where('plans.0.annualSavings', '357600')
                ->where('plans.1.slug', 'growth')
                ->where('plans.1.prices.monthly.amount', '299000')
                ->where('plans.1.prices.annual.amount', '2870400')
                ->where('plans.1.annualSavings', '717600')
                ->where('plans.2.slug', 'pro')
                ->where('plans.2.prices.monthly.amount', '599000')
                ->where('plans.2.prices.annual.amount', '5750400')
                ->where('plans.2.annualSavings', '1437600')
                ->where('plans.1.features.0.code', 'cafe_profile')
                ->where('plans.1.features.1.code', 'menu_management')
                ->where('plans.1.features.2.code', 'operating_hours')
            );
    }

    public function test_catalog_seeder_is_idempotent_and_does_not_create_subscriptions(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $this->seed(SubscriptionPlanCatalogSeeder::class);

        $this->assertDatabaseCount('subscription_plans', 3);
        $this->assertDatabaseCount('subscription_plan_prices', 6);
        $this->assertDatabaseCount('subscription_plan_features', 18);
        $this->assertDatabaseCount('subscriptions', 0);
    }

    public function test_catalog_seeder_refuses_to_overwrite_a_price_version(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $price = SubscriptionPlanPrice::query()
            ->whereHas('plan', fn ($query) => $query->where('slug', 'starter'))
            ->where('billing_interval', BillingInterval::MONTHLY)
            ->firstOrFail();
        DB::table('subscription_plan_prices')->where('id', $price->id)->update(['amount' => 123_456]);

        try {
            $this->seed(SubscriptionPlanCatalogSeeder::class);
            $this->fail('The seeder must reject a mismatched existing version rather than overwrite it.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Add a new version', $exception->getMessage());
        }

        $this->assertDatabaseHas('subscription_plan_prices', ['id' => $price->id, 'amount' => 123_456]);
    }

    public function test_future_price_version_is_not_public_before_its_effective_start(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $current = SubscriptionPlanPrice::query()
            ->whereHas('plan', fn ($query) => $query->where('slug', 'starter'))
            ->where('billing_interval', BillingInterval::MONTHLY)
            ->firstOrFail();
        $future = $current->replicate();
        $future->version = 2;
        $future->amount = 159_000;
        $future->effective_from = now()->addDay();
        $future->save();

        $this->get(route('pricing'))
            ->assertInertia(fn ($page) => $page->where('plans.0.prices.monthly.amount', '149000'));

        $this->travelTo(now()->addDays(2));

        $this->get(route('pricing'))
            ->assertInertia(fn ($page) => $page
                ->where('plans.0.prices.monthly.amount', '159000')
                ->where('plans.0.prices.monthly.version', 2));
    }

    public function test_public_catalog_hides_inactive_plans_and_unavailable_features(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $growth = SubscriptionPlan::query()->where('slug', 'growth')->firstOrFail();
        $growth->features()->where('feature_code', 'homepage_spotlight')->update(['is_implemented' => false]);
        $growth->update(['status' => 'inactive']);

        $this->get(route('pricing'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('plans', 2)
                ->where('plans.0.slug', 'starter')
                ->where('plans.1.slug', 'pro')
                ->missing('plans.0.features.3')
            );
    }

    public function test_public_catalog_has_an_empty_state_when_no_plan_is_available(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        SubscriptionPlan::query()->update(['status' => 'inactive']);

        $this->get(route('pricing'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('plans', 0));
    }

    public function test_owner_registration_does_not_activate_a_subscription_or_trial(): void
    {
        Notification::fake();
        $this->seed(SubscriptionPlanCatalogSeeder::class);

        $this->post(route('register', ['role' => 'owner', 'plan' => 'starter']), [
            'name' => 'Cafe Owner',
            'email' => 'new-owner@example.test',
            'password' => 'Strong-Owner-Password-2026!',
            'password_confirmation' => 'Strong-Owner-Password-2026!',
            'role' => 'owner',
        ])->assertRedirect();

        $this->assertDatabaseCount('subscriptions', 0);
    }

    public function test_one_effective_subscription_per_cafe_is_enforced_but_history_is_retained(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $cafe = Cafe::factory()->create();
        $price = SubscriptionPlanPrice::query()->firstOrFail();

        Subscription::factory()->for($cafe)->for($price, 'price')->create([
            'status' => SubscriptionStatus::PENDING_PAYMENT,
        ]);

        try {
            Subscription::factory()->for($cafe)->for($price, 'price')->create([
                'status' => SubscriptionStatus::ACTIVE,
            ]);
            $this->fail('A cafe cannot hold two effective subscriptions.');
        } catch (QueryException) {
            $this->assertDatabaseCount('subscriptions', 1);
        }

        $historical = Subscription::query()->firstOrFail();
        $historical->forceFill(['status' => SubscriptionStatus::CANCELED])->save();

        Subscription::factory()->for($cafe)->for($price, 'price')->create([
            'status' => SubscriptionStatus::PENDING_PAYMENT,
        ]);

        $this->assertDatabaseCount('subscriptions', 2);
        $this->assertDatabaseHas('subscriptions', [
            'id' => $historical->id,
            'status' => SubscriptionStatus::CANCELED->value,
            'effective_cafe_id' => null,
        ]);
    }

    public function test_price_versions_and_feature_codes_have_database_uniqueness(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $monthly = SubscriptionPlanPrice::query()->where('billing_interval', 'monthly')->firstOrFail();

        $newVersion = $monthly->replicate();
        $newVersion->version = 2;
        $newVersion->effective_from = now()->addMonth();
        $newVersion->save();

        $this->assertDatabaseHas('subscription_plan_prices', [
            'subscription_plan_id' => $monthly->subscription_plan_id,
            'billing_interval' => 'monthly',
            'version' => 2,
        ]);

        $this->expectException(QueryException::class);
        $monthly->plan->features()->create([
            'feature_code' => 'cafe_profile',
            'feature_value' => true,
            'is_implemented' => true,
        ]);
    }

    public function test_plan_prices_and_subscription_history_are_restricted_from_deletion(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $plan = SubscriptionPlan::query()->where('slug', 'starter')->firstOrFail();

        try {
            $plan->delete();
            $this->fail('A plan with historical prices and features must not be hard-deleted.');
        } catch (LogicException) {
            $this->assertDatabaseHas('subscription_plans', ['id' => $plan->id]);
        }

        $cafe = Cafe::factory()->create();
        $price = $plan->prices()->where('billing_interval', 'monthly')->firstOrFail();
        $subscription = Subscription::factory()->for($cafe)->for($price, 'price')->create([
            'status' => SubscriptionStatus::CANCELED,
        ]);

        try {
            $cafe->delete();
            $this->fail('A cafe with subscription history must not be hard-deleted.');
        } catch (QueryException) {
            $this->assertDatabaseHas('subscriptions', ['id' => $subscription->id]);
            $this->assertDatabaseHas('cafes', ['id' => $cafe->id]);
        }
    }

    public function test_model_prevents_mutating_or_deleting_a_versioned_price(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $price = SubscriptionPlanPrice::query()->firstOrFail();
        $originalAmount = $price->amount;

        try {
            $price->update(['amount' => $originalAmount + 1]);
            $this->fail('Versioned prices must not be edited in place.');
        } catch (LogicException) {
            $this->assertDatabaseHas('subscription_plan_prices', ['id' => $price->id, 'amount' => $originalAmount]);
        }

        $this->expectException(LogicException::class);
        $price->delete();
    }

    public function test_feature_catalog_rejects_codes_outside_the_allowlist(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $plan = SubscriptionPlan::query()->where('slug', 'starter')->firstOrFail();

        $this->expectException(InvalidArgumentException::class);
        $plan->features()->create([
            'feature_code' => 'verified_cafe',
            'feature_value' => true,
            'is_implemented' => true,
        ]);
    }
}

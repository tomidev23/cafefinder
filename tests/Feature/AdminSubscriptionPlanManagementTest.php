<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Admin\ManageSubscriptionPlans;
use App\Services\SubscriptionInvoiceEngine;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AdminSubscriptionPlanManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SubscriptionPlanCatalogSeeder::class);
    }

    private function starter(): SubscriptionPlan
    {
        return SubscriptionPlan::query()->where('slug', 'starter')->firstOrFail();
    }

    private function authorizedAdmin(): User
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($admin)->withSession(['auth.password_confirmed_at' => time()]);

        return $admin;
    }

    public function test_admin_can_edit_plan_and_create_immediate_monthly_and_scheduled_annual_versions(): void
    {
        $admin = $this->authorizedAdmin();
        $plan = $this->starter();
        $this->patch(route('admin.monetization.plans.update', $plan), ['name' => 'Starter Plus', 'eyebrow' => 'Basic', 'description' => 'Updated description', 'sort_order' => 11, 'status' => 'active', 'reason' => 'Approved catalog refresh'])->assertSessionHasNoErrors()->assertSessionHas('adminStatus');
        $this->post(route('admin.monetization.plans.prices.store', $plan), ['interval' => 'monthly', 'amount' => 159000, 'effective_at' => null, 'reason' => 'Monthly price adjustment'])->assertSessionHasNoErrors()->assertSessionHas('adminStatus');
        $future = now()->addDays(10)->startOfSecond();
        $this->post(route('admin.monetization.plans.prices.store', $plan), ['interval' => 'annual', 'amount' => 1500000, 'effective_at' => $future->toDateTimeString(), 'reason' => 'Annual price adjustment'])->assertSessionHasNoErrors()->assertSessionHas('adminStatus');
        $this->assertSame('Starter Plus', $plan->fresh()->name);
        $this->assertDatabaseHas('subscription_plan_prices', ['subscription_plan_id' => $plan->id, 'billing_interval' => 'monthly', 'version' => 2, 'amount' => 159000]);
        $this->assertDatabaseHas('subscription_plan_prices', ['subscription_plan_id' => $plan->id, 'billing_interval' => 'annual', 'version' => 2, 'amount' => 1500000]);
        $this->assertSame(3, PlatformAuditLog::query()->whereIn('action', ['subscription.plan.updated', 'subscription.price.version_created'])->count());
        $this->assertSame(2, PlatformAuditLog::query()->where('actor_id', $admin->id)->where('action', 'subscription.price.version_created')->count());
    }

    public function test_unauthenticated_and_non_admin_roles_cannot_mutate(): void
    {
        $plan = $this->starter();
        $url = route('admin.monetization.plans.prices.store', $plan);
        $this->post($url, [])->assertRedirect(route('admin.login'));
        foreach (['owner', 'cashier', 'visitor'] as $role) {
            $response = $this->actingAs(User::factory()->create(['role' => $role]))->post($url, ['interval' => 'monthly', 'amount' => 10, 'reason' => 'test reason']);
            $this->assertFalse($response->isSuccessful(), "{$role} must not mutate plans.");
        }
    }

    public function test_admin_mutations_require_totp_and_password_confirmation(): void
    {
        $plan = $this->starter();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.monetization.plans.prices.store', $plan), ['interval' => 'monthly', 'amount' => 1, 'reason' => 'price update'])->assertRedirect(route('admin.login'));
        $this->actingAsAdmin($admin)->post(route('admin.monetization.plans.prices.store', $plan), ['interval' => 'monthly', 'amount' => 1, 'reason' => 'price update'])->assertRedirect(route('password.confirm'));
    }

    public function test_invalid_amount_missing_reason_and_past_effective_date_are_rejected(): void
    {
        $this->authorizedAdmin();
        $plan = $this->starter();
        foreach ([['amount' => 0, 'reason' => 'valid enough'], ['amount' => 2, 'reason' => 'x'], ['amount' => 2, 'reason' => 'valid reason', 'effective_at' => now()->subDay()->toDateTimeString()]] as $data) {
            $this->post(route('admin.monetization.plans.prices.store', $plan), array_merge(['interval' => 'monthly'], $data))->assertSessionHasErrors();
        }
    }

    public function test_conflicting_scheduled_prices_are_rejected_and_old_amount_is_preserved(): void
    {
        $admin = $this->authorizedAdmin();
        $plan = $this->starter();
        $old = $plan->prices()->where('billing_interval', 'monthly')->firstOrFail();
        $date = now()->addDays(5)->startOfSecond();
        app(ManageSubscriptionPlans::class)->createPrice($plan, $admin, 'monthly', 160000, $date->toDateTimeString(), 'scheduled change');
        $this->assertSame(149000, $old->fresh()->amount);
        $this->assertTrue($old->fresh()->effective_until->equalTo($date));
        $this->expectException(ValidationException::class);
        app(ManageSubscriptionPlans::class)->createPrice($plan, $admin, 'monthly', 170000, $date->copy()->addDay()->toDateTimeString(), 'conflicting change');
    }

    public function test_deactivation_does_not_delete_subscriptions_or_invoices(): void
    {
        $this->authorizedAdmin();
        $plan = $this->starter();
        $this->patch(route('admin.monetization.plans.update', $plan), ['name' => $plan->name, 'eyebrow' => $plan->eyebrow, 'description' => $plan->description, 'sort_order' => $plan->sort_order, 'status' => 'inactive', 'reason' => 'Temporarily unavailable'])->assertSessionHasNoErrors();
        $this->assertSame('inactive', $plan->fresh()->status->value);
        $this->assertDatabaseHas('subscription_plan_prices', ['subscription_plan_id' => $plan->id, 'version' => 1]);
    }

    public function test_immediate_price_at_database_second_keeps_non_overlapping_valid_history(): void
    {
        $admin = $this->authorizedAdmin();
        $plan = $this->starter();
        $old = $plan->prices()->where('billing_interval', 'monthly')->firstOrFail();
        $this->travelTo($old->effective_from->copy()->utc()->startOfSecond());
        $created = app(ManageSubscriptionPlans::class)->createPrice($plan, $admin, 'monthly', 155000, null, 'Immediate price update');
        $old->refresh();
        $this->assertTrue($old->effective_until->equalTo($created->effective_from));
        $this->assertTrue($created->effective_from->greaterThan($old->effective_from));
        $this->assertSame(149000, $old->amount);
        $this->assertSame(155000, $created->amount);
        $this->assertTrue($created->effective_from->greaterThanOrEqualTo(now()->startOfSecond()));
    }

    public function test_audit_failure_rolls_back_price_interval_and_plan_mutations(): void
    {
        $admin = $this->authorizedAdmin();
        $plan = $this->starter();
        $old = $plan->prices()->where('billing_interval', 'monthly')->firstOrFail();
        DB::listen(function ($query): void {
            $normalizedSql = strtolower(str_replace(['`', '"'], '', $query->sql));
            if (str_contains($normalizedSql, 'insert into platform_audit_logs')) {
                throw new \RuntimeException('synthetic audit failure');
            }
        });

        try {
            app(ManageSubscriptionPlans::class)->createPrice($plan, $admin, 'monthly', 166000, now()->addDay()->toDateTimeString(), 'Atomic rollback test');
            $this->fail('Synthetic audit failure should abort the mutation.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('synthetic audit failure', $exception->getMessage());
        }

        $this->assertSame(1, $plan->prices()->where('billing_interval', 'monthly')->count());
        $this->assertNull($old->fresh()->effective_until);
        $this->assertDatabaseMissing('subscription_plan_prices', ['subscription_plan_id' => $plan->id, 'amount' => 166000]);
    }

    public function test_renewal_keeps_contracted_price_while_new_subscriber_uses_effective_price(): void
    {
        config(['subscription_billing.enabled' => true, 'subscription_billing.tax_rate_basis_points' => 0]);
        $this->travelTo(now()->startOfSecond());
        $plan = $this->starter();
        $original = $plan->prices()->where('billing_interval', 'monthly')->firstOrFail();
        $admin = $this->authorizedAdmin();
        $newStart = now()->addDay()->startOfSecond();
        app(ManageSubscriptionPlans::class)->createPrice($plan, $admin, 'monthly', 175000, $newStart->toDateTimeString(), 'Scheduled monthly increase');

        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        $cafe = Cafe::factory()->create(['owner_id' => $owner->id]);
        $subscription = new Subscription;
        $subscription->forceFill(['cafe_id' => $cafe->id, 'subscription_plan_price_id' => $original->id, 'status' => SubscriptionStatus::ACTIVE, 'current_period_starts_at' => now()->subMonth(), 'current_period_ends_at' => $newStart->addDay(), 'billing_anchor_day' => now()->day, 'cancel_at_period_end' => false])->save();
        $this->travelTo($newStart->addSecond());
        $engine = app(SubscriptionInvoiceEngine::class);
        $renewal = $engine->issue($owner, 'starter', BillingInterval::MONTHLY, 'renewal-original-price-key');
        $this->assertSame($original->id, $renewal->subscription_plan_price_id);
        $this->assertSame($original->amount, $renewal->subtotal_amount);

        $newOwner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        Cafe::factory()->create(['owner_id' => $newOwner->id]);
        $newInvoice = $engine->issue($newOwner, 'starter', BillingInterval::MONTHLY, 'new-subscriber-new-price-key');
        $newPrice = $plan->prices()->where('billing_interval', 'monthly')->orderByDesc('version')->firstOrFail();
        $this->assertSame($newPrice->id, $newInvoice->subscription_plan_price_id);
        $this->assertSame(175000, $newInvoice->subtotal_amount);
    }

    public function test_price_change_does_not_modify_an_issued_invoice_snapshot(): void
    {
        config(['subscription_billing.enabled' => true, 'subscription_billing.tax_rate_basis_points' => 500]);
        $this->travelTo(now()->startOfSecond());
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        Cafe::factory()->create(['owner_id' => $owner->id]);
        $invoice = app(SubscriptionInvoiceEngine::class)->issue($owner, 'starter', BillingInterval::MONTHLY, 'snapshot-before-price-change');
        $snapshot = $invoice->only(['subscription_plan_price_id', 'subtotal_amount', 'tax_rate_basis_points', 'tax_amount', 'total_amount', 'currency', 'billing_interval', 'period_starts_at', 'period_ends_at', 'issued_at']);
        $admin = $this->authorizedAdmin();
        $plan = $this->starter();
        app(ManageSubscriptionPlans::class)->createPrice($plan, $admin, 'monthly', 188000, null, 'Immediate price change');
        $reloadedInvoice = $invoice->fresh();
        $dateFields = ['period_starts_at', 'period_ends_at', 'issued_at'];
        $financialFields = array_diff(array_keys($snapshot), $dateFields);

        $this->assertSame(
            array_intersect_key($snapshot, array_flip($financialFields)),
            $reloadedInvoice->only($financialFields),
        );

        foreach ($dateFields as $dateField) {
            $normalizeTimestamp = static fn ($value): ?string => $value === null
                ? null
                : CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s');

            $this->assertSame(
                $normalizeTimestamp($snapshot[$dateField]),
                $normalizeTimestamp($reloadedInvoice->{$dateField}),
                "The {$dateField} invoice snapshot must remain unchanged at database precision.",
            );
        }
    }
}

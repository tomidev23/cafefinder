<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionInvoicePurpose;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OwnerSubscriptionDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SubscriptionPlanCatalogSeeder::class);
        config([
            'subscription_billing.enabled' => false,
            'subscription_billing.tax_rate_basis_points' => null,
            'subscription_billing.midtrans.server_key' => null,
            'subscription_billing.midtrans.is_production' => false,
            'subscription_billing.midtrans.live_payments_enabled' => false,
            'subscriptions.trial_rollout_enabled' => false,
            'subscriptions.growth_trial_benefits_enabled' => false,
            'subscriptions.entitlements_enabled' => false,
            'subscriptions.features.homepage_spotlight' => false,
            'subscriptions.features.search_priority' => false,
            'subscriptions.features.owner_insights' => false,
            'subscriptions.features.promotional_slots' => false,
        ]);
    }

    public function test_owner_without_a_cafe_sees_no_subscription_and_only_backend_catalog_data(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->get(route('owner.subscription.dashboard'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Owner/Subscription')
                ->where('cafe', null)
                ->where('subscription', null)
                ->where('billing.enabled', false)
                ->where('billing.invoiceEnabled', false)
                ->where('billing.paymentEnabled', false)
                ->where('billing.reason', 'billing_unavailable')
                ->where('trial.eligible', false)
                ->where('trial.reason', 'cafe_not_available')
                ->has('plans', 3)
                ->where('plans.0.slug', 'starter')
                ->where('plans.0.prices.monthly.amount', '149000')
                ->where('plans.0.prices.annual.amount', '1430400')
                ->missing('serverKey')
                ->missing('midtransServerKey')
                ->missing('paymentCredential'));
    }

    public function test_dashboard_is_available_to_an_active_verified_owner_and_cafe_without_subscription_is_not_labeled_starter(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();

        $this->actingAs($owner)->get(route('owner.subscription.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Owner/Subscription')
                ->where('cafe.id', $cafe->id)
                ->where('cafe.name', $cafe->name)
                ->where('subscription', null)
                ->where('promotions.usage', 0)
                ->where('promotions.limit', 0)
                ->where('promotions.eligible', false)
                ->where('trial.rolloutEnabled', false)
                ->where('entitlements.denialReason', 'subscription_required')
                ->where('billing.invoiceEnabled', false)
                ->missing('subscription.currentPlan')
                ->missing('subscription.payment'));
    }

    public function test_guest_and_non_owner_roles_cannot_access_subscription_dashboard_or_billing_history(): void
    {
        $this->get(route('owner.subscription.dashboard'))->assertRedirect(route('login'));
        $this->get(route('owner.subscription.invoices.index'))->assertRedirect(route('login'));
        $this->get(route('owner.subscription.payments.index'))->assertRedirect(route('login'));

        foreach (['visitor', 'cashier', 'admin'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->assertDeniedResponse($this->actingAs($user)->get(route('owner.subscription.dashboard')));
            $this->assertDeniedResponse($this->actingAs($user)->get(route('owner.subscription.invoices.index')));
            $this->assertDeniedResponse($this->actingAs($user)->get(route('owner.subscription.payments.index')));
        }
    }

    public function test_unverified_or_deactivated_owner_is_denied_by_existing_subscription_gate(): void
    {
        $unverified = User::factory()->unverified()->create(['role' => 'owner']);
        $deactivated = User::factory()->create(['role' => 'owner', 'deactivated_at' => now()]);

        $this->assertDeniedResponse($this->actingAs($unverified)->get(route('owner.subscription.dashboard')));
        $this->assertDeniedResponse($this->actingAs($deactivated)->get(route('owner.subscription.dashboard')));
    }

    public function test_effective_subscription_uses_lifecycle_status_and_exposes_only_allowlisted_summary(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $price = $this->price('growth', BillingInterval::ANNUAL);
        $periodStart = CarbonImmutable::parse('2026-01-31 00:00:00', 'UTC');
        $subscription = $this->subscription($cafe, $price, [
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => $periodStart,
            'current_period_ends_at' => $periodStart->addYearNoOverflow(),
            'billing_anchor_day' => 31,
        ]);

        $this->actingAs($owner)->get(route('owner.subscription.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Owner/Subscription')
                ->where('subscription.id', $subscription->id)
                ->where('subscription.status', 'active')
                ->where('subscription.effectivePlan.slug', 'growth')
                ->where('subscription.effectivePlan.name', 'Growth')
                ->where('subscription.effectivePlan.interval', 'annual')
                ->where('subscription.effectivePlan.amount', '2870400')
                ->where('subscription.currentPeriodStartsAt', $periodStart->toISOString())
                ->where('subscription.currentPeriodEndsAt', $periodStart->addYearNoOverflow()->toISOString())
                ->has('subscription.benefits')
                ->missing('subscription.billing_anchor_day')
                ->missing('subscription.password')
                ->missing('subscription.provider_order_id')
                ->where('entitlements.plan', null)
                ->where('entitlements.denialReason', 'entitlements_temporarily_unavailable'));
    }

    public function test_invoice_history_is_paginated_filtered_and_scoped_to_the_authenticated_owners_cafe(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        [$otherOwner, $otherCafe] = $this->ownerWithCafe();
        $price = $this->price('starter', BillingInterval::MONTHLY);
        $subscription = $this->subscription($cafe, $price);
        $otherSubscription = $this->subscription($otherCafe, $price);

        for ($index = 1; $index <= 12; $index++) {
            $issuedAt = CarbonImmutable::parse("2026-11-{$index} 12:00:00", 'UTC');
            $this->invoice($cafe, $subscription, $price, "CF-OWNER-{$index}", $issuedAt, $index === 12 ? SubscriptionInvoiceStatus::PAID : SubscriptionInvoiceStatus::ISSUED);
        }
        $otherInvoice = $this->invoice(
            $otherCafe,
            $otherSubscription,
            $price,
            'CF-OTHER-OWNER',
            CarbonImmutable::parse('2026-11-30 12:00:00', 'UTC'),
        );

        $response = $this->actingAs($owner)->getJson(route('owner.subscription.invoices.index', [
            'status' => SubscriptionInvoiceStatus::ISSUED->value,
            'from' => '2026-11-01',
            'to' => '2026-11-30',
        ]));

        $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertCount(10, $response->json('data'));
        $this->assertSame(2, $response->json('last_page'));
        $this->assertSame(11, $response->json('total'));
        $this->assertNotContains($otherInvoice->invoice_number, array_column($response->json('data'), 'invoiceNumber'));

        $response->assertJsonPath('data.0.plan.name', 'Starter')
            ->assertJsonPath('data.0.currency', 'IDR')
            ->assertJsonPath('data.0.subtotal', '149000')
            ->assertJsonPath('data.0.total', '149000');
    }

    public function test_payment_history_is_paginated_owner_scoped_and_does_not_expose_provider_identifiers(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        [, $otherCafe] = $this->ownerWithCafe();
        $price = $this->price('starter', BillingInterval::MONTHLY);
        $subscription = $this->subscription($cafe, $price);
        $otherSubscription = $this->subscription($otherCafe, $price);
        $invoice = $this->invoice($cafe, $subscription, $price, 'CF-PAYMENT-OWNER');
        $otherInvoice = $this->invoice($otherCafe, $otherSubscription, $price, 'CF-PAYMENT-OTHER');
        $payment = $this->payment($invoice, 'SP-OWNER-REFERENCE', 'CF-OWNER-PROVIDER-ORDER');
        $otherPayment = $this->payment($otherInvoice, 'SP-OTHER-REFERENCE', 'CF-OTHER-PROVIDER-ORDER');

        $response = $this->actingAs($owner)->getJson(route('owner.subscription.payments.index'));

        $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame([$payment->id], array_column($response->json('data'), 'id'));
        $this->assertSame($invoice->invoice_number, $response->json('data.0.invoiceNumber'));
        $this->assertSame('149000', $response->json('data.0.amount'));
        $this->assertArrayNotHasKey('provider_order_id', $response->json('data.0'));
        $this->assertArrayNotHasKey('provider_transaction_id', $response->json('data.0'));
        $this->assertArrayNotHasKey('failure_code', $response->json('data.0'));
        $this->assertNotSame($otherPayment->id, $response->json('data.0.id'));
    }

    public function test_invalid_history_status_and_reversed_local_date_filters_are_rejected(): void
    {
        [$owner] = $this->ownerWithCafe();

        $this->actingAs($owner)->getJson(route('owner.subscription.invoices.index', ['status' => 'paid_by_browser']))
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->actingAs($owner)->getJson(route('owner.subscription.payments.index', [
            'from' => '2026-12-20',
            'to' => '2026-12-01',
        ]))->assertStatus(422);
    }

    private function owner(): User
    {
        return User::factory()->create(['role' => 'owner']);
    }

    private function assertDeniedResponse(TestResponse $response): void
    {
        $this->assertContains($response->getStatusCode(), [302, 401, 403]);
        $this->assertFalse($response->isSuccessful());
    }

    /** @return array{User, Cafe} */
    private function ownerWithCafe(): array
    {
        $owner = $this->owner();
        $cafe = Cafe::factory()->create(['owner_id' => $owner->id]);

        return [$owner, $cafe];
    }

    private function price(string $planSlug, BillingInterval $interval): SubscriptionPlanPrice
    {
        return SubscriptionPlanPrice::query()
            ->where('billing_interval', $interval->value)
            ->whereHas('plan', fn ($query) => $query->where('slug', $planSlug))
            ->firstOrFail();
    }

    /** @param array<string, mixed> $attributes */
    private function subscription(Cafe $cafe, SubscriptionPlanPrice $price, array $attributes = []): Subscription
    {
        $subscription = new Subscription;
        $subscription->forceFill([
            'cafe_id' => $cafe->id,
            'subscription_plan_price_id' => $price->id,
            'status' => SubscriptionStatus::PENDING_PAYMENT,
            'cancel_at_period_end' => false,
            ...$attributes,
        ])->save();

        return $subscription;
    }

    private function invoice(
        Cafe $cafe,
        Subscription $subscription,
        SubscriptionPlanPrice $price,
        string $invoiceNumber,
        ?CarbonImmutable $issuedAt = null,
        SubscriptionInvoiceStatus $status = SubscriptionInvoiceStatus::ISSUED,
    ): SubscriptionInvoice {
        $issuedAt ??= CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC');
        $invoice = new SubscriptionInvoice;
        $invoice->forceFill([
            'cafe_id' => $cafe->id,
            'subscription_id' => $subscription->id,
            'subscription_plan_price_id' => $price->id,
            'invoice_number' => $invoiceNumber,
            'idempotency_key' => strtolower($invoiceNumber),
            'cycle_key' => strtolower($invoiceNumber),
            'purpose' => SubscriptionInvoicePurpose::INITIAL_PURCHASE,
            'status' => $status,
            'plan_slug_snapshot' => $price->plan->slug,
            'plan_name_snapshot' => $price->plan->name,
            'price_version_snapshot' => $price->version,
            'billing_interval' => $price->billing_interval,
            'currency' => 'IDR',
            'subtotal_amount' => $price->amount,
            'tax_rate_basis_points' => 0,
            'tax_amount' => 0,
            'total_amount' => $price->amount,
            'issued_at' => $issuedAt,
            'due_at' => $issuedAt->addHour(),
            'expires_at' => $issuedAt->addHour(),
            'paid_at' => $status === SubscriptionInvoiceStatus::PAID ? $issuedAt : null,
        ])->save();

        return $invoice;
    }

    private function payment(SubscriptionInvoice $invoice, string $reference, string $providerOrderId): SubscriptionPayment
    {
        $payment = new SubscriptionPayment;
        $payment->forceFill([
            'subscription_invoice_id' => $invoice->id,
            'reference' => $reference,
            'provider' => 'midtrans',
            'provider_order_id' => $providerOrderId,
            'idempotency_key' => strtolower($reference),
            'payment_method' => 'qris',
            'currency' => 'IDR',
            'amount' => $invoice->total_amount,
            'status' => SubscriptionPaymentStatus::SUCCESSFUL,
            'application_status' => SubscriptionPaymentApplicationStatus::PENDING,
            'provider_amount' => $invoice->total_amount,
            'provider_currency' => 'IDR',
            'verified_at' => now()->utc(),
        ])->save();

        return $payment;
    }
}

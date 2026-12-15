<?php

namespace Tests\Feature;

use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\Subscription;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\Admin\MonitoringPeriod;
use App\Services\Admin\SubscriptionMonetizationDashboard;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminMonetizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        config([
            'subscription_billing.enabled' => false,
            'subscription_billing.midtrans.live_payments_enabled' => false,
            'subscription_billing.midtrans.is_production' => false,
            'subscriptions.trial_rollout_enabled' => false,
            'subscriptions.growth_trial_benefits_enabled' => false,
            'subscriptions.entitlements_enabled' => false,
            'subscriptions.features.homepage_spotlight' => false,
            'subscriptions.features.search_priority' => false,
            'subscriptions.features.owner_insights' => false,
            'subscriptions.features.promotional_slots' => false,
        ]);
    }

    public function test_every_monetization_endpoint_requires_a_fully_authenticated_active_admin(): void
    {
        $routes = [
            route('admin.monetization.index'),
            route('admin.monetization.subscriptions.index'),
            route('admin.monetization.plans.index'),
            route('admin.monetization.invoices.index'),
            route('admin.monetization.payments.index'),
            route('admin.monetization.reconciliation.index'),
            route('admin.monetization.export', ['type' => 'receipts']),
            route('admin.monetization.subscriptions.show', 1),
            route('admin.monetization.invoices.show', 1),
            route('admin.monetization.payments.show', 1),
        ];
        $this->get($routes[0])->assertRedirect(route('admin.login'));

        foreach (['owner', 'cashier', 'visitor'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            foreach ($routes as $route) {
                $this->assertFalse($this->actingAs($user)->get($route)->isSuccessful(), "{$role} must be denied monetization monitoring.");
            }
        }

        $adminWithoutTotp = User::factory()->create(['role' => 'admin']);
        $this->actingAs($adminWithoutTotp)->get($routes[0])->assertRedirect(route('admin.login'));

        $inactive = User::factory()->create(['role' => 'admin', 'deactivated_at' => now()]);
        $this->actingAsAdmin($inactive)->get($routes[0])->assertRedirect(route('login'));
    }

    public function test_empty_monetization_dashboard_reports_zero_without_fake_platform_revenue(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAsAdmin($admin)->get(route('admin.monetization.index', ['period' => 'today']))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn ($page) => $page->component('Admin/Monetization/Overview')
                ->where('snapshot.totalCafes', 0)
                ->where('snapshot.activePaidSubscriptions', 0)
                ->where('snapshot.activeTrialSubscriptions', 0)
                ->where('financial.activePaidMrr', '0')
                ->where('financial.annualizedRecurringRevenue', '0')
                ->where('financial.arpa', '0')
                ->where('financial.verifiedReceipts.count', 0)
                ->where('receiptTrend', [])
                ->where('rollouts.billing', false)
                ->where('rollouts.trial', false)
                ->where('rollouts.entitlements', false)
                ->missing('financial.merchantRevenue')
                ->missing('financial.netRevenue'));
    }

    public function test_monetization_overview_reads_total_cafe_count_once(): void
    {
        $cafeCountQueries = 0;

        DB::listen(function (QueryExecuted $query) use (&$cafeCountQueries): void {
            if (preg_match('/^select count\(\*\) as [`"]aggregate[`"] from [`"]cafes[`"]$/i', trim($query->sql)) === 1) {
                $cafeCountQueries++;
            }
        });

        $overview = app(SubscriptionMonetizationDashboard::class)->overview(
            app(MonitoringPeriod::class)->resolve(['period' => '30d']),
        );

        $this->assertSame(0, $overview['snapshot']['totalCafes']);
        $this->assertSame(0, $overview['snapshot']['cafesWithoutEffectiveSubscription']);
        $this->assertSame(1, $cafeCountQueries);
    }

    public function test_current_subscription_mrr_uses_immutable_price_version_and_excludes_trial_grace_and_pending(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 11:30:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin']);
        $monthly = $this->subscription('starter', 'monthly', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->utc()->subDays(1),
            'current_period_ends_at' => now()->utc()->addDays(29),
        ]);
        $this->subscription('growth', 'annual', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->utc()->subDays(10),
            'current_period_ends_at' => now()->utc()->addDays(355),
        ]);
        $this->subscription('pro', 'monthly', SubscriptionStatus::TRIALING, [
            'trial_starts_at' => now()->utc()->subDays(2),
            'trial_ends_at' => now()->utc()->addDays(12),
        ]);
        $this->subscription('growth', 'monthly', SubscriptionStatus::PAST_DUE, [
            'current_period_starts_at' => now()->utc()->subDays(40),
            'current_period_ends_at' => now()->utc()->subDays(3),
            'grace_period_ends_at' => now()->utc()->addDays(4),
        ]);
        $this->subscription('starter', 'monthly', SubscriptionStatus::PENDING_PAYMENT);
        $this->subscription('pro', 'annual', SubscriptionStatus::EXPIRED);

        $this->actingAsAdmin($admin)->get(route('admin.monetization.index'))
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('snapshot.totalCafes', 6)
            ->where('snapshot.activePaidSubscriptions', 2)
            ->where('snapshot.activeTrialSubscriptions', 1)
            ->where('snapshot.gracePeriodSubscriptions', 1)
            ->where('snapshot.pendingPaymentSubscriptions', 1)
            ->where('snapshot.expiredSubscriptions', 1)
            ->where('financial.activePaidMrr', '388200')
            ->where('financial.annualizedRecurringRevenue', '4658400')
            ->where('financial.arpa', '194100')
            ->where('financial.arpaCafeCount', 2));
        CarbonImmutable::setTestNow();
    }

    public function test_overview_uses_effective_subscription_status_at_period_boundaries(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 12:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin']);
        $this->subscription('growth', 'monthly', SubscriptionStatus::TRIALING, [
            'trial_starts_at' => now()->utc()->subDays(14),
            'trial_ends_at' => now()->utc()->subSecond(),
        ]);
        $this->subscription('starter', 'monthly', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->utc()->subMonth(),
            'current_period_ends_at' => now()->utc()->subDay(),
            'grace_period_ends_at' => now()->utc()->addDays(6),
        ]);
        $this->subscription('growth', 'annual', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->utc()->subMonth(),
            'current_period_ends_at' => now()->utc()->subSecond(),
            'cancel_at_period_end' => true,
        ]);
        $this->subscription('pro', 'annual', SubscriptionStatus::PAST_DUE, [
            'current_period_starts_at' => now()->utc()->subYear(),
            'current_period_ends_at' => now()->utc()->subDays(8),
            'grace_period_ends_at' => now()->utc()->subSecond(),
        ]);

        $this->actingAsAdmin($admin)->get(route('admin.monetization.index'))
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('snapshot.cafesWithEffectiveSubscription', 1)
            ->where('snapshot.activeTrialSubscriptions', 0)
            ->where('snapshot.activePaidSubscriptions', 0)
            ->where('snapshot.gracePeriodSubscriptions', 1)
            ->where('snapshot.expiredSubscriptions', 2)
            ->where('snapshot.canceledSubscriptions', 1));
        CarbonImmutable::setTestNow();
    }

    public function test_verified_receipts_use_verified_period_and_do_not_double_count_invoice_joins(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 11:30:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin']);
        $subscription = $this->subscription('starter', 'monthly', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->utc()->subDay(),
            'current_period_ends_at' => now()->utc()->addMonth(),
        ]);
        $invoice = $this->invoice($subscription, 149000, 13000);
        $this->payment($invoice, 'SP-VERIFIED-001', 149000, SubscriptionPaymentStatus::SUCCESSFUL, SubscriptionPaymentApplicationStatus::APPLIED, now()->utc()->subMinutes(5));
        $this->payment($invoice, 'SP-PENDING-001', 149000, SubscriptionPaymentStatus::PENDING, SubscriptionPaymentApplicationStatus::PENDING, null);
        $this->payment($invoice, 'SP-UNAPPLIED-001', 100000, SubscriptionPaymentStatus::RECONCILIATION_REQUIRED, SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED, now()->utc()->subMinutes(3));
        $unattributedPayment = $this->payment($invoice, 'SP-UNATTRIBUTED-001', 0, SubscriptionPaymentStatus::RECONCILIATION_REQUIRED, SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED, now()->utc()->subMinutes(2));
        DB::table('subscription_payments')->where('id', $unattributedPayment)->update([
            'provider_amount' => null,
            'provider_currency' => null,
        ]);

        $this->actingAsAdmin($admin)->get(route('admin.monetization.index', ['period' => 'today']))
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('financial.verifiedReceipts.count', 3)
            ->where('financial.verifiedReceipts.amountIdr', '249000')
            ->where('financial.verifiedReceipts.appliedCount', 1)
            ->where('financial.verifiedReceipts.appliedAmountIdr', '149000')
            ->where('financial.verifiedReceipts.reconciliationRequiredCount', 2)
            ->where('financial.verifiedReceipts.reconciliationRequiredAmountIdr', '100000')
            ->where('financial.verifiedReceipts.unattributedAmountOrCurrencyCount', 1)
            ->where('financial.grossInvoiceIssued.count', 1)
            ->where('financial.grossInvoiceIssued.taxSnapshotAmount', '13000')
            ->where('financial.outstandingInvoices.count', 0)
            ->where('financial.outstandingInvoices.amount', '0')
            ->where('receiptTrend.0.amount', '249000'));
        $this->get(route('admin.monetization.payments.index', ['period' => 'today', 'status' => 'successful']))
            ->assertOk()->assertInertia(fn ($page) => $page->where('payments.data.0.verified', true));
        CarbonImmutable::setTestNow();
    }

    public function test_subscription_invoice_and_payment_views_are_paginated_and_hide_provider_secrets(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $subscription = $this->subscription('starter', 'monthly', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->utc()->subDay(),
            'current_period_ends_at' => now()->utc()->addMonth(),
        ]);
        $invoice = $this->invoice($subscription, 149000, 0, '=SUM(1,1)');
        $payment = $this->payment($invoice, 'SP-MONITOR-001', 149000, SubscriptionPaymentStatus::PENDING, SubscriptionPaymentApplicationStatus::PENDING);
        DB::table('subscription_webhook_events')->insert([
            'provider' => 'midtrans', 'event_fingerprint' => hash('sha256', 'monetization-event'),
            'verification_status' => 'verified', 'processing_status' => 'failed',
            'subscription_payment_id' => $payment, 'received_at' => now()->utc(), 'processed_at' => now()->utc(),
            'failure_code' => 'unknown_order_reference', 'created_at' => now()->utc(), 'updated_at' => now()->utc(),
        ]);

        $this->actingAsAdmin($admin)->get(route('admin.monetization.subscriptions.index', ['search' => 'Starter Cafe']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Monetization/Subscriptions/Index')
            ->where('subscriptions.total', 1)->where('subscriptions.data.0.cafe.name', 'Starter Cafe')
            ->missing('subscriptions.data.0.owner.email')->missing('subscriptions.data.0.owner.password'));
        $this->get(route('admin.monetization.subscriptions.show', $subscription->id))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Monetization/Subscriptions/Show')
                ->where('subscription.id', $subscription->id)->missing('subscription.owner.email')->missing('subscription.remember_token'));
        $this->get(route('admin.monetization.invoices.index', ['period' => '30d']))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Monetization/Invoices/Index')->where('invoices.total', 1));
        $this->get(route('admin.monetization.invoices.show', $invoice))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Monetization/Invoices/Show')->where('invoice.total', '149000'));
        $this->get(route('admin.monetization.payments.index', ['period' => '30d']))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Monetization/Payments/Index')->where('payments.total', 1)
                ->missing('payments.data.0.provider_order_id')->missing('payments.data.0.checkout_url')->missing('payments.data.0.failure_code'));
        $this->get(route('admin.monetization.payments.show', $payment))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Monetization/Payments/Show')
                ->where('payment.verified', false)
                ->where('webhooks.0.reason', 'Referensi pembayaran tidak dikenal')
                ->missing('payment.provider_order_id')->missing('payment.rawPayload')->missing('webhooks.0.eventFingerprint'));
        $this->get(route('admin.monetization.reconciliation.index', ['period' => '30d']))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Monetization/Reconciliation/Index')
                ->where('issues.total', 0)->where('scheduledApplications.total', 0)
                ->where('webhookEvents.total', 1)->where('webhookEvents.data.0.reason', 'Referensi pembayaran tidak dikenal'));
    }

    public function test_early_verified_payment_is_separated_from_reconciliation_anomaly(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $subscription = $this->subscription('starter', 'monthly', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->utc()->subDay(),
            'current_period_ends_at' => now()->utc()->addMonth(),
        ]);
        $invoice = $this->invoice($subscription, 149000, 0);
        DB::table('subscription_invoices')->where('id', $invoice)->update([
            'period_starts_at' => now()->utc()->addDays(20),
            'period_ends_at' => now()->utc()->addDays(50),
        ]);
        $this->payment($invoice, 'SP-EARLY-RENEWAL', 149000, SubscriptionPaymentStatus::SUCCESSFUL, SubscriptionPaymentApplicationStatus::PENDING, now()->utc());

        $this->actingAsAdmin($admin)->get(route('admin.monetization.reconciliation.index', ['period' => 'today']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Monetization/Reconciliation/Index')
            ->where('issues.total', 0)->where('scheduledApplications.total', 1)
            ->where('scheduledApplications.data.0.status', 'successful')
            ->where('scheduledApplications.data.0.applicationStatus', 'pending'));
    }

    public function test_receipt_period_boundary_uses_jakarta_calendar_day_and_utc_storage(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 12:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin']);
        $outsideSubscription = $this->subscription('starter', 'monthly', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->utc()->subDay(), 'current_period_ends_at' => now()->utc()->addMonth(),
        ]);
        $insideSubscription = $this->subscription('growth', 'monthly', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->utc()->subDay(), 'current_period_ends_at' => now()->utc()->addMonth(),
        ]);
        $outsideInvoice = $this->invoice($outsideSubscription, 149000, 0);
        $insideInvoice = $this->invoice($insideSubscription, 299000, 0);
        $this->payment($outsideInvoice, 'SP-JKT-OUTSIDE', 149000, SubscriptionPaymentStatus::SUCCESSFUL, SubscriptionPaymentApplicationStatus::APPLIED, CarbonImmutable::parse('2026-12-12 16:59:59', 'UTC'));
        $this->payment($insideInvoice, 'SP-JKT-INSIDE', 299000, SubscriptionPaymentStatus::SUCCESSFUL, SubscriptionPaymentApplicationStatus::APPLIED, CarbonImmutable::parse('2026-12-12 17:00:00', 'UTC'));

        $this->actingAsAdmin($admin)->get(route('admin.monetization.index', ['period' => 'today']))
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('period.from', '2026-12-13')
            ->where('financial.verifiedReceipts.count', 1)
            ->where('financial.verifiedReceipts.amountIdr', '299000')
            ->where('receiptTrend.0.date', '2026-12-13'));
        CarbonImmutable::setTestNow();
    }

    public function test_subscription_invoice_and_payment_tables_paginate_server_side(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $lastSubscription = null;
        $lastInvoice = null;
        for ($index = 0; $index < 26; $index++) {
            $lastSubscription = $this->subscription('starter', 'monthly', SubscriptionStatus::ACTIVE, [
                'current_period_starts_at' => now()->utc()->subDay(),
                'current_period_ends_at' => now()->utc()->addMonth(),
            ]);
            $lastInvoice = $this->invoice($lastSubscription, 149000, 0);
            $this->payment($lastInvoice, 'SP-PAGE-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT), 149000, SubscriptionPaymentStatus::PENDING, SubscriptionPaymentApplicationStatus::PENDING);
        }

        $this->actingAsAdmin($admin)->get(route('admin.monetization.subscriptions.index', ['page' => 2]))
            ->assertOk()->assertInertia(fn ($page) => $page->where('subscriptions.total', 26)->where('subscriptions.current_page', 2)->has('subscriptions.data', 6));
        $this->get(route('admin.monetization.invoices.index', ['page' => 2, 'period' => '30d']))
            ->assertOk()->assertInertia(fn ($page) => $page->where('invoices.total', 26)->where('invoices.current_page', 2)->has('invoices.data', 6));
        $this->get(route('admin.monetization.payments.index', ['page' => 2, 'period' => '30d']))
            ->assertOk()->assertInertia(fn ($page) => $page->where('payments.total', 26)->where('payments.current_page', 2)->has('payments.data', 1));
    }

    public function test_plans_are_read_only_and_all_monetization_routes_have_no_mutating_verbs(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->subscription('starter', 'monthly', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->utc()->subDay(),
            'current_period_ends_at' => now()->utc()->addMonth(),
        ]);
        $this->subscription('growth', 'monthly', SubscriptionStatus::TRIALING, [
            'trial_starts_at' => now()->utc()->subDay(),
            'trial_ends_at' => now()->utc()->addDays(13),
        ]);
        $this->subscription('pro', 'annual', SubscriptionStatus::PAST_DUE, [
            'current_period_starts_at' => now()->utc()->subYear(),
            'current_period_ends_at' => now()->utc()->subDay(),
            'grace_period_ends_at' => now()->utc()->addDays(6),
        ]);
        $this->actingAsAdmin($admin)->get(route('admin.monetization.plans.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Monetization/Plans/Index')
                ->where('plans.0.slug', 'starter')->where('plans.0.currentMonthly.amount', '149000')
                ->where('plans.0.currentAnnual.amount', '1430400')
                ->where('plans.0.prices.1.effectiveSubscriptions', 1)
                ->where('plans.1.slug', 'growth')->where('plans.1.currentMonthly.amount', '299000')
                ->where('plans.1.currentAnnual.amount', '2870400')
                ->where('plans.1.prices.1.effectiveSubscriptions', 1)
                ->where('plans.2.slug', 'pro')->where('plans.2.currentMonthly.amount', '599000')
                ->where('plans.2.currentAnnual.amount', '5750400')
                ->where('plans.2.prices.0.effectiveSubscriptions', 1));

        foreach ([
            '/admin/monetization', '/admin/monetization/subscriptions', '/admin/monetization/plans',
            '/admin/monetization/invoices', '/admin/monetization/payments', '/admin/monetization/reconciliation',
        ] as $path) {
            $this->post($path)->assertMethodNotAllowed();
            $this->patch($path)->assertMethodNotAllowed();
            $this->delete($path)->assertMethodNotAllowed();
        }
    }

    public function test_monetization_csv_escapes_formula_cells_and_exports_only_allowlisted_fields(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->subscription('starter', 'monthly', SubscriptionStatus::ACTIVE, [
            'current_period_starts_at' => now()->utc()->subDay(),
            'current_period_ends_at' => now()->utc()->addMonth(),
        ], '=HYPERLINK("https://invalid.test")');

        $csv = $this->actingAsAdmin($admin)->get(route('admin.monetization.export', ['type' => 'subscriptions']))
            ->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->assertHeader('cache-control', 'no-store, private')->streamedContent();

        $this->assertSame(
            ['id', 'cafe', 'owner', 'plan', 'billing_interval', 'effective_status', 'current_period_starts_at', 'current_period_ends_at', 'created_at'],
            str_getcsv(strtok($csv, "\n")),
        );
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('password', $csv);
        $this->assertStringNotContainsString('remember_token', $csv);
        $this->assertStringNotContainsString('provider_order_id', $csv);
    }

    private function subscription(string $slug, string $interval, SubscriptionStatus $status, array $period = [], ?string $cafeName = null): Subscription
    {
        $owner = User::factory()->create(['role' => 'owner', 'name' => 'Owner Billing Test']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['name' => $cafeName ?? ucfirst($slug).' Cafe']);
        $planId = DB::table('subscription_plans')->where('slug', $slug)->value('id');
        $price = SubscriptionPlanPrice::query()->where('subscription_plan_id', $planId)
            ->where('billing_interval', $interval)->where('version', 1)->firstOrFail();

        return Subscription::factory()->create([
            'cafe_id' => $cafe->id,
            'subscription_plan_price_id' => $price->id,
            'status' => $status,
            'current_period_starts_at' => null,
            'current_period_ends_at' => null,
            'trial_starts_at' => null,
            'trial_ends_at' => null,
            'grace_period_ends_at' => null,
            ...$period,
        ]);
    }

    private function invoice(Subscription $subscription, int $subtotal, int $tax, ?string $invoiceNumber = null): int
    {
        $price = $subscription->price;

        return DB::table('subscription_invoices')->insertGetId([
            'cafe_id' => $subscription->cafe_id,
            'subscription_id' => $subscription->id,
            'subscription_plan_price_id' => $price->id,
            'invoice_number' => $invoiceNumber ?? 'SINV-TEST-'.str($subscription->id)->padLeft(5, '0'),
            'idempotency_key' => 'idem-'.$subscription->id,
            'cycle_key' => 'cycle-'.$subscription->id,
            'purpose' => 'initial_purchase',
            'status' => 'issued',
            'plan_slug_snapshot' => $price->plan->slug,
            'plan_name_snapshot' => $price->plan->name,
            'price_version_snapshot' => $price->version,
            'billing_interval' => $price->billing_interval->value,
            'currency' => 'IDR',
            'subtotal_amount' => $subtotal,
            'tax_rate_basis_points' => $tax > 0 ? 1000 : 0,
            'tax_amount' => $tax,
            'total_amount' => $subtotal + $tax,
            'period_starts_at' => now()->utc(),
            'period_ends_at' => now()->utc()->addMonth(),
            'issued_at' => now()->utc(),
            'due_at' => now()->utc()->addDay(),
            'expires_at' => now()->utc()->addDay(),
            'created_at' => now()->utc(),
            'updated_at' => now()->utc(),
        ]);
    }

    private function payment(
        int $invoiceId,
        string $reference,
        int $amount,
        SubscriptionPaymentStatus $status,
        SubscriptionPaymentApplicationStatus $applicationStatus,
        mixed $verifiedAt = null,
    ): int {
        return DB::table('subscription_payments')->insertGetId([
            'subscription_invoice_id' => $invoiceId,
            'reference' => $reference,
            'provider' => 'midtrans',
            'provider_order_id' => 'CF-'.str($reference)->replace('-', ''),
            'provider_transaction_id' => $verifiedAt ? 'MID-'.str($reference)->replace('-', '') : null,
            'idempotency_key' => hash('sha256', $reference),
            'payment_method' => 'qris',
            'currency' => 'IDR',
            'amount' => $amount,
            'provider_amount' => $verifiedAt ? $amount : null,
            'provider_currency' => $verifiedAt ? 'IDR' : null,
            'status' => $status->value,
            'application_status' => $applicationStatus->value,
            'verified_at' => $verifiedAt,
            'subscription_applied_at' => $applicationStatus === SubscriptionPaymentApplicationStatus::APPLIED ? $verifiedAt : null,
            'created_at' => now()->utc(),
            'updated_at' => now()->utc(),
        ]);
    }
}

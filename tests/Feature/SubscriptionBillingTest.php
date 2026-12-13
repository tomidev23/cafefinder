<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\CafePromotionStatus;
use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlanPrice;
use App\Models\SubscriptionWebhookEvent;
use App\Models\User;
use App\Services\CafePromotionService;
use App\Services\Payments\MidtransSnapGateway;
use App\Services\SubscriptionDowngradePromotionSelectionService;
use App\Services\SubscriptionInvoiceEngine;
use App\Services\SubscriptionLifecycle;
use App\Services\SubscriptionPaymentApplication;
use App\Services\SubscriptionPaymentReconciler;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use PDOException;
use Tests\TestCase;

class SubscriptionBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SubscriptionPlanCatalogSeeder::class);
        config([
            'subscription_billing.enabled' => true,
            'subscription_billing.tax_rate_basis_points' => 0,
            'subscription_billing.midtrans.server_key' => 'SB-test-server-key',
            'subscription_billing.midtrans.signature_secret_key' => 'SB-test-signature-secret',
            'subscription_billing.midtrans.previous_signature_secret_key' => null,
            'subscription_billing.midtrans.client_key' => null,
            'subscription_billing.midtrans.is_production' => false,
            'subscription_billing.midtrans.live_payments_enabled' => false,
            'subscription_billing.invoice_expiration_minutes' => 60,
        ]);
    }

    public function test_owner_invoice_uses_server_price_snapshot_tax_and_idempotency(): void
    {
        [$owner] = $this->ownerWithCafe();

        $payload = [
            'plan_slug' => 'starter',
            'billing_interval' => 'annual',
            'idempotency_key' => 'invoice-create-key-0001',
        ];
        $first = $this->actingAs($owner)->postJson(route('owner.subscription.invoices.store'), $payload);
        $retry = $this->actingAs($owner)->postJson(route('owner.subscription.invoices.store'), $payload);

        $first->assertCreated()
            ->assertJsonPath('invoice.subtotal', '1430400')
            ->assertJsonPath('invoice.tax', '0')
            ->assertJsonPath('invoice.total', '1430400')
            ->assertJsonPath('invoice.status', SubscriptionInvoiceStatus::ISSUED->value);
        $retry->assertOk()->assertJsonPath('invoice.invoiceNumber', $first->json('invoice.invoiceNumber'));
        $this->assertDatabaseCount('subscription_invoices', 1);
        $this->assertDatabaseHas('subscriptions', ['status' => SubscriptionStatus::PENDING_PAYMENT->value]);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'subscription.invoice.issued']);
    }

    public function test_tax_missing_blocks_invoice_without_creating_financial_records(): void
    {
        [$owner] = $this->ownerWithCafe();
        config(['subscription_billing.tax_rate_basis_points' => null]);

        $this->actingAs($owner)->postJson(route('owner.subscription.invoices.store'), [
            'plan_slug' => 'starter',
            'billing_interval' => 'monthly',
            'idempotency_key' => 'invoice-tax-unset-key-001',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('billing');

        $this->assertDatabaseCount('subscription_invoices', 0);
        $this->assertDatabaseCount('subscriptions', 0);
    }

    public function test_checkout_uses_restricted_midtrans_sandbox_channels_and_is_recoverable(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-never-returned',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/test-session',
            ], 201),
        ]);
        [$owner] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);

        $response = $this->actingAs($owner)->postJson(route('owner.subscription.invoices.payments.store', $invoice->id), [
            'payment_method' => 'qris',
            'idempotency_key' => 'start-payment-key-0001',
        ]);

        $response->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('payment.status', SubscriptionPaymentStatus::PENDING->value)
            ->assertJsonPath('payment.checkoutUrl', 'https://app.sandbox.midtrans.com/snap/v2/vtweb/test-session');
        Http::assertSent(fn ($request): bool => $request->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $request['transaction_details']['gross_amount'] === 149000
            && $request['enabled_payments'] === ['other_qris']);

        $payment = SubscriptionPayment::query()->firstOrFail();
        $rawCheckoutUrl = DB::table('subscription_payments')->where('id', $payment->id)->value('checkout_url');
        $this->assertNotSame('https://app.sandbox.midtrans.com/snap/v2/vtweb/test-session', $rawCheckoutUrl);
        $this->assertStringNotContainsString('snap-token-never-returned', $response->getContent());
        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $owner->id,
            'action' => 'subscription.payment_attempt.provider_checkout_created',
        ]);

        $this->actingAs($owner)->getJson(route('owner.subscription.invoices.show', $invoice->id))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('invoice.payments.0.checkoutUrl', 'https://app.sandbox.midtrans.com/snap/v2/vtweb/test-session');
    }

    public function test_forged_webhook_is_rejected_without_status_lookup_or_activation(): void
    {
        Http::preventStrayRequests();
        [$owner] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        $payload = $this->notification($payment, str_repeat('0', 128));

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $payload)->assertForbidden();

        $this->assertDatabaseHas('subscription_webhook_events', [
            'verification_status' => 'rejected',
            'failure_code' => 'invalid_signature',
        ]);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'status' => SubscriptionPaymentStatus::PENDING->value,
        ]);
        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::ISSUED->value,
        ]);
    }

    public function test_webhook_signature_uses_the_separate_midtrans_signature_secret_key(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        $status = $this->settledStatus($payment);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($status, 200),
        ]);

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $this->notification(
            $payment,
            $this->signature($payment, '149000.00'),
        ))->assertOk();

        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'application_status' => SubscriptionPaymentApplicationStatus::APPLIED->value,
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'cafe_id' => $cafe->id,
            'status' => SubscriptionStatus::ACTIVE->value,
        ]);
        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://api.sandbox.midtrans.com/'));
    }

    public function test_webhook_signature_rotation_accepts_previous_secret_without_using_server_key(): void
    {
        config(['subscription_billing.midtrans.previous_signature_secret_key' => 'SB-previous-signature-secret']);
        [$owner, $cafe] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($this->settledStatus($payment), 200),
        ]);

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $this->notification(
            $payment,
            $this->signature($payment, '149000.00', 'SB-previous-signature-secret'),
        ))->assertOk();

        $this->assertDatabaseHas('subscriptions', [
            'cafe_id' => $cafe->id,
            'status' => SubscriptionStatus::ACTIVE->value,
        ]);
    }

    public function test_server_key_is_not_accepted_as_a_notification_signature_secret(): void
    {
        Http::preventStrayRequests();
        [$owner] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $this->notification(
            $payment,
            $this->signature($payment, '149000.00', 'SB-test-server-key'),
        ))->assertForbidden();

        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'status' => SubscriptionPaymentStatus::PENDING->value,
        ]);
    }

    public function test_production_status_reconciliation_keeps_production_endpoint_when_live_checkout_is_disabled(): void
    {
        config([
            'subscription_billing.midtrans.is_production' => true,
            'subscription_billing.midtrans.live_payments_enabled' => false,
        ]);
        Http::fake([
            'https://api.midtrans.com/v2/*/status' => Http::response(['order_id' => 'CF-prod-order'], 200),
        ]);

        $result = app(MidtransSnapGateway::class)->transactionStatus('CFprod-order');

        $this->assertTrue($result->available);
        $this->assertTrue($result->found);
        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://api.midtrans.com/'));
    }

    public function test_gateway_refuses_to_create_production_checkout_when_live_payments_are_disabled(): void
    {
        config([
            'subscription_billing.midtrans.is_production' => true,
            'subscription_billing.midtrans.live_payments_enabled' => false,
        ]);
        Http::preventStrayRequests();
        $payment = new SubscriptionPayment;
        $payment->forceFill(['provider_order_id' => 'CF-order', 'amount' => 149000, 'payment_method' => 'qris']);

        $result = app(MidtransSnapGateway::class)->createCheckout($payment, [
            'expires_at' => now()->addMinutes(10)->toISOString(),
            'invoice_number' => 'CF-INV-TEST',
            'plan_name_snapshot' => 'Starter',
            'billing_interval' => 'monthly',
        ]);

        $this->assertFalse($result->accepted);
        $this->assertSame('production_payments_disabled', $result->failureCode);
    }

    public function test_invalid_webhook_signature_cannot_poison_a_later_valid_notification(): void
    {
        Http::preventStrayRequests();
        [$owner, $cafe] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        $notification = $this->notification($payment, str_repeat('0', 128));
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($this->settledStatus($payment), 200),
        ]);

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $notification)->assertForbidden();
        $notification['signature_key'] = $this->signature($payment, '149000.00');
        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $notification)->assertOk();

        $this->assertDatabaseCount('subscription_webhook_events', 2);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'application_status' => SubscriptionPaymentApplicationStatus::APPLIED->value,
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'cafe_id' => $cafe->id,
            'status' => SubscriptionStatus::ACTIVE->value,
        ]);
        Http::assertSentCount(1);
    }

    public function test_idempotency_key_cannot_be_reused_for_a_different_plan(): void
    {
        [$owner] = $this->ownerWithCafe();
        $key = 'invoice-create-key-reuse-01';

        $this->actingAs($owner)->postJson(route('owner.subscription.invoices.store'), [
            'plan_slug' => 'starter',
            'billing_interval' => 'monthly',
            'idempotency_key' => $key,
        ])->assertCreated();

        $this->actingAs($owner)->postJson(route('owner.subscription.invoices.store'), [
            'plan_slug' => 'pro',
            'billing_interval' => 'monthly',
            'idempotency_key' => $key,
        ])->assertUnprocessable()->assertJsonValidationErrors('billing');

        $this->assertDatabaseCount('subscription_invoices', 1);
    }

    public function test_payment_attempt_retry_returns_existing_pending_attempt(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-never-returned',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/test-session',
            ], 201),
        ]);
        [$owner] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payload = ['payment_method' => 'virtual_account', 'idempotency_key' => 'payment-attempt-retry-01'];

        $first = $this->actingAs($owner)->postJson(route('owner.subscription.invoices.payments.store', $invoice->id), $payload);
        $retry = $this->actingAs($owner)->postJson(route('owner.subscription.invoices.payments.store', $invoice->id), $payload);

        $first->assertCreated()->assertJsonPath('payment.status', SubscriptionPaymentStatus::PENDING->value);
        $retry->assertCreated()->assertJsonPath('payment.reference', $first->json('payment.reference'));
        $this->assertDatabaseCount('subscription_payments', 1);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['enabled_payments'] === [
            'permata_va', 'bca_va', 'bni_va', 'bri_va', 'cimb_va', 'danamon_va', 'bsi_va', 'seabank_va', 'saqu_va', 'echannel',
        ]);
    }

    public function test_reused_creating_attempt_is_reconciled_instead_of_creating_a_second_provider_order(): void
    {
        Http::preventStrayRequests();
        [$owner] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice, SubscriptionPaymentStatus::CREATING);

        $response = $this->actingAs($owner)->postJson(route('owner.subscription.invoices.payments.store', $invoice->id), [
            'payment_method' => 'qris',
            'idempotency_key' => 'retry-existing-creating-01',
        ]);

        $response->assertCreated()
            ->assertJsonPath('payment.reference', $payment->reference)
            ->assertJsonPath('payment.status', SubscriptionPaymentStatus::CREATING->value);
        $this->assertDatabaseCount('subscription_payments', 1);
        Http::assertNothingSent();
    }

    public function test_expired_invoice_does_not_create_a_payment_attempt(): void
    {
        [$owner] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $this->travel(61)->minutes();
        Http::preventStrayRequests();

        $this->actingAs($owner)->postJson(route('owner.subscription.invoices.payments.store', $invoice->id), [
            'payment_method' => 'qris',
            'idempotency_key' => 'expired-invoice-payment-01',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('subscription_payments', 0);
        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::EXPIRED->value,
        ]);
    }

    public function test_live_renewal_invoice_blocks_changing_its_plan_target(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $starter = SubscriptionPlanPrice::query()
            ->whereHas('plan', fn ($query) => $query->where('slug', 'starter'))
            ->where('billing_interval', 'monthly')
            ->firstOrFail();
        $subscription = new Subscription;
        $subscription->forceFill([
            'cafe_id' => $cafe->id,
            'subscription_plan_price_id' => $starter->id,
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subMonthNoOverflow()->utc(),
            'current_period_ends_at' => now()->addDays(10)->utc(),
            'billing_anchor_day' => now()->day,
            'cancel_at_period_end' => false,
        ])->save();
        $payload = [
            'plan_slug' => 'starter',
            'billing_interval' => 'monthly',
            'idempotency_key' => 'renewal-invoice-initial-01',
        ];

        $this->actingAs($owner)->postJson(route('owner.subscription.invoices.store'), $payload)->assertCreated();
        $this->actingAs($owner)->postJson(route('owner.subscription.invoices.store'), [
            ...$payload,
            'plan_slug' => 'pro',
            'idempotency_key' => 'renewal-invoice-change-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('billing');

        $this->assertDatabaseCount('subscription_invoices', 1);
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'scheduled_subscription_plan_price_id' => null,
        ]);
    }

    public function test_duplicate_successful_payment_is_recorded_for_review_without_second_activation(): void
    {
        Http::preventStrayRequests();
        [$owner, $cafe] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $first = $this->createPayment($invoice);
        $second = $this->createPayment($invoice);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::sequence()
                ->push($this->settledStatus($first), 200)
                ->push($this->settledStatus($second, ['transaction_id' => 'second-midtrans-txn']), 200),
        ]);

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $this->notification(
            $first,
            $this->signature($first, '149000.00'),
        ))->assertOk();
        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $this->notification(
            $second,
            $this->signature($second, '149000.00'),
        ))->assertOk();

        $this->assertSame(1, Subscription::query()->where('cafe_id', $cafe->id)->where('status', SubscriptionStatus::ACTIVE)->count());
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $second->id,
            'status' => SubscriptionPaymentStatus::SUCCESSFUL->value,
            'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED->value,
        ]);
        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::PAID->value,
        ]);
    }

    public function test_actual_provider_transaction_reference_conflict_is_reconciled_without_duplicate_entitlement(): void
    {
        Http::preventStrayRequests();
        [$firstOwner, $firstCafe] = $this->ownerWithCafe();
        [$secondOwner, $secondCafe] = $this->ownerWithCafe();
        $firstInvoice = $this->createInvoice($firstOwner);
        $secondInvoice = $this->createInvoice($secondOwner);
        $firstPayment = $this->createPayment($firstInvoice);
        $secondPayment = $this->createPayment($secondInvoice);
        $transactionId = 'shared-provider-transaction';
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::sequence()
                ->push($this->settledStatus($firstPayment, ['transaction_id' => $transactionId]), 200)
                ->push($this->settledStatus($secondPayment, ['transaction_id' => $transactionId]), 200),
        ]);

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $this->notification(
            $firstPayment,
            $this->signature($firstPayment, '149000.00'),
        ))->assertOk();
        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $this->notification(
            $secondPayment,
            $this->signature($secondPayment, '149000.00'),
        ))->assertOk();

        $this->assertDatabaseHas('subscription_payments', [
            'id' => $secondPayment->id,
            'provider_transaction_id' => null,
            'status' => SubscriptionPaymentStatus::SUCCESSFUL->value,
            'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED->value,
            'failure_code' => 'provider_transaction_reference_conflict',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'cafe_id' => $firstCafe->id,
            'status' => SubscriptionStatus::ACTIVE->value,
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'cafe_id' => $secondCafe->id,
            'status' => SubscriptionStatus::PENDING_PAYMENT->value,
        ]);
        $this->assertSame(1, Subscription::query()->where('status', SubscriptionStatus::ACTIVE)->count());
        $this->assertDatabaseHas('platform_audit_logs', [
            'action' => 'subscription.payment.reconciliation_required',
            'target_type' => SubscriptionPayment::class,
            'target_id' => (string) $secondPayment->id,
        ]);
    }

    public function test_unrelated_database_exceptions_are_retryable_and_never_mislabeled_as_provider_conflicts(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        $otherPayment = $this->createPayment($invoice);

        $unrelatedUniqueViolation = $this->captureQueryException(fn () => DB::table('subscription_payments')
            ->where('id', $otherPayment->id)
            ->update(['reference' => $payment->reference]));

        $foreignKeyViolation = $this->captureQueryException(fn () => DB::table('subscription_payments')->insert([
            'subscription_invoice_id' => 999999999,
            'reference' => 'SP-'.str()->ulid(),
            'provider' => 'midtrans',
            'provider_order_id' => 'CF'.str()->ulid(),
            'idempotency_key' => hash('sha256', 'invalid-payment-'.str()->ulid()),
            'payment_method' => 'qris',
            'currency' => 'IDR',
            'amount' => $invoice->total_amount,
            'status' => SubscriptionPaymentStatus::PENDING->value,
            'application_status' => SubscriptionPaymentApplicationStatus::PENDING->value,
            'created_at' => now()->utc(),
            'updated_at' => now()->utc(),
        ]));

        $unexpectedDatabaseException = $this->captureQueryException(fn () => DB::table('missing_subscription_test_table')->first());
        $retryExhaustion = new PDOException('transaction retry limit reached', 40001);
        $retryExhaustion->errorInfo = ['40001', 1213, 'transaction retry limit reached'];
        $retryExhaustion = new QueryException('mariadb', 'UPDATE subscriptions SET status = ?', [], $retryExhaustion);
        $exceptions = [
            $unrelatedUniqueViolation,
            $foreignKeyViolation,
            $unexpectedDatabaseException,
            $retryExhaustion,
        ];

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::sequence()
                ->push($this->settledStatus($payment, ['transaction_id' => 'conflict-test-1']), 200)
                ->push($this->settledStatus($payment, ['transaction_id' => 'conflict-test-2']), 200)
                ->push($this->settledStatus($payment, ['transaction_id' => 'conflict-test-3']), 200)
                ->push($this->settledStatus($payment, ['transaction_id' => 'conflict-test-4']), 200),
        ]);
        Log::spy();

        foreach ($exceptions as $index => $exception) {
            $application = Mockery::mock(SubscriptionPaymentApplication::class);
            $application->shouldReceive('apply')->once()->andThrow($exception);
            app()->instance(SubscriptionPaymentApplication::class, $application);

            $notification = $this->notification(
                $payment,
                $this->signature($payment, '149000.00'),
            );
            $notification['transaction_id'] = 'notification-conflict-test-'.($index + 1);

            $this->postJson(route('api.webhooks.midtrans.subscriptions'), $notification)->assertServiceUnavailable();
        }

        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'status' => SubscriptionPaymentStatus::PENDING->value,
            'application_status' => SubscriptionPaymentApplicationStatus::PENDING->value,
            'provider_transaction_id' => null,
        ]);
        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::ISSUED->value,
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'cafe_id' => $cafe->id,
            'status' => SubscriptionStatus::PENDING_PAYMENT->value,
        ]);
        $this->assertDatabaseCount('subscription_webhook_events', count($exceptions));
        $this->assertSame(
            count($exceptions),
            SubscriptionWebhookEvent::query()->where('processing_status', 'failed')
                ->where('failure_code', 'settlement_processing_failed')->count(),
        );
        $this->assertSame(0, PlatformAuditLog::query()->where('action', 'subscription.payment.verified_and_applied')->count());
        Log::shouldHaveReceived('error')->times(count($exceptions))->with(
            'Verified subscription settlement could not be applied; reconciliation is required.',
            Mockery::on(fn (array $context): bool => isset($context['payment_id'], $context['webhook_event_id'])
                && $context['failure_code'] === 'settlement_processing_failed'
                && ! array_key_exists('sql', $context)
                && ! array_key_exists('bindings', $context)
                && ! array_key_exists('signature', $context)
                && ! array_key_exists('payload', $context)),
        );
        $this->assertSame(0, SubscriptionPayment::query()
            ->where('failure_code', 'provider_transaction_reference_conflict')
            ->count());
    }

    public function test_timely_settlement_is_applied_after_invoice_expiry_job_ran(): void
    {
        Http::preventStrayRequests();
        [$owner, $cafe] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        $invoice->forceFill(['status' => SubscriptionInvoiceStatus::EXPIRED])->save();
        $settlementTime = now('Asia/Jakarta')->addMinutes(30)->format('Y-m-d H:i:s');
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($this->settledStatus($payment, [
                'settlement_time' => $settlementTime,
            ]), 200),
        ]);

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $this->notification(
            $payment,
            $this->signature($payment, '149000.00'),
        ))->assertOk();

        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::PAID->value,
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'cafe_id' => $cafe->id,
            'status' => SubscriptionStatus::ACTIVE->value,
        ]);
    }

    public function test_out_of_order_pending_notification_does_not_downgrade_applied_payment(): void
    {
        Http::preventStrayRequests();
        [$owner] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($this->settledStatus($payment), 200),
        ]);
        $settledNotification = $this->notification($payment, $this->signature($payment, '149000.00'));
        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $settledNotification)->assertOk();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response([
                ...$this->settledStatus($payment),
                'transaction_status' => 'pending',
            ], 200),
        ]);
        $olderNotification = [
            ...$settledNotification,
            'transaction_status' => 'pending',
            'transaction_time' => '2026-12-12 09:58:00',
            'settlement_time' => null,
        ];
        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $olderNotification)->assertOk();

        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'status' => SubscriptionPaymentStatus::SUCCESSFUL->value,
            'application_status' => SubscriptionPaymentApplicationStatus::APPLIED->value,
        ]);
        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::PAID->value,
        ]);
    }

    public function test_early_renewal_uses_invoice_price_and_preserves_month_end_billing_anchor(): void
    {
        Http::preventStrayRequests();
        [$owner, $cafe] = $this->ownerWithCafe();
        $renewalPaidAt = CarbonImmutable::create(2027, 1, 10, 3, 0, 0, 'UTC');
        $this->travelTo($renewalPaidAt);
        $currentPrice = SubscriptionPlanPrice::query()
            ->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->where('billing_interval', 'monthly')
            ->firstOrFail();
        $targetPrice = SubscriptionPlanPrice::query()
            ->whereHas('plan', fn ($query) => $query->where('slug', 'starter'))
            ->where('billing_interval', 'monthly')
            ->firstOrFail();
        $periodEnd = CarbonImmutable::create(2027, 1, 31, 0, 0, 0, 'UTC');
        $subscription = new Subscription;
        $subscription->forceFill([
            'cafe_id' => $cafe->id,
            'subscription_plan_price_id' => $currentPrice->id,
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => $periodEnd->subMonthNoOverflow(),
            'current_period_ends_at' => $periodEnd,
            'billing_anchor_day' => 31,
            'cancel_at_period_end' => false,
        ])->save();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        $this->assertSame($targetPrice->id, $invoice->subscription_plan_price_id);
        $this->assertSame($targetPrice->id, $subscription->fresh()->scheduled_subscription_plan_price_id);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($this->settledStatus($payment, [
                'settlement_time' => $renewalPaidAt->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            ]), 200),
        ]);

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $this->notification(
            $payment,
            $this->signature($payment, '149000.00'),
        ))->assertOk();

        $subscription->refresh();
        $this->assertSame($periodEnd->toDateTimeString(), $invoice->period_starts_at?->toDateTimeString());
        $this->assertSame('2027-02-28 00:00:00', $invoice->period_ends_at?->toDateTimeString());
        $this->assertSame(31, $subscription->billing_anchor_day);
        $this->assertSame('2027-01-31 00:00:00', $subscription->current_period_ends_at?->utc()->toDateTimeString());
        $this->assertSame($currentPrice->id, $subscription->subscription_plan_price_id);
        $this->assertSame($targetPrice->id, $subscription->scheduled_subscription_plan_price_id);
        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::PAID->value,
            'paid_at' => $renewalPaidAt->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'status' => SubscriptionPaymentStatus::SUCCESSFUL->value,
            'application_status' => SubscriptionPaymentApplicationStatus::PENDING->value,
        ]);

        $this->assertSame(['checked' => 0, 'applied' => 0, 'deferred' => 0, 'review' => 0], app(SubscriptionPaymentReconciler::class)->run(10));

        $this->travelTo($periodEnd);
        $this->assertSame(['checked' => 1, 'applied' => 1, 'deferred' => 0, 'review' => 0], app(SubscriptionPaymentReconciler::class)->run(10));
        $subscription->refresh();
        $this->assertSame($periodEnd->toDateTimeString(), $subscription->current_period_starts_at?->utc()->toDateTimeString());
        $this->assertSame('2027-02-28 00:00:00', $subscription->current_period_ends_at?->utc()->toDateTimeString());
        $this->assertSame($targetPrice->id, $subscription->subscription_plan_price_id);
        $this->assertNull($subscription->scheduled_subscription_plan_price_id);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'application_status' => SubscriptionPaymentApplicationStatus::APPLIED->value,
        ]);
    }

    public function test_verified_downgrade_reconciles_excess_promotions_in_the_payment_transaction(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $cafe->forceFill(['is_open' => true])->save();
        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.promotional_slots' => true,
            'subscription_billing.invoice_expiration_minutes' => 10080,
        ]);
        SubscriptionPlanPrice::query()->whereHas('plan', fn ($query) => $query->whereIn('slug', ['growth', 'pro']))
            ->whereHas('plan.features', fn ($query) => $query->where('feature_code', SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value))
            ->update(['is_available' => true]);
        DB::table('subscription_plan_features')->whereIn('subscription_plan_id', function ($query): void {
            $query->select('id')->from('subscription_plans')->whereIn('slug', ['growth', 'pro']);
        })->where('feature_code', SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value)->update(['is_implemented' => true]);

        $currentPrice = SubscriptionPlanPrice::query()
            ->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->where('billing_interval', 'monthly')->firstOrFail();
        $periodEnd = CarbonImmutable::instance(now())->utc()->addDays(2);
        $subscription = Subscription::factory()->for($cafe)->for($currentPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => $periodEnd->subMonthNoOverflow(),
            'current_period_ends_at' => $periodEnd,
            'billing_anchor_day' => $periodEnd->day,
        ]);

        $promotions = [];
        foreach (['Earlier promotion', 'Second promotion', 'Third promotion'] as $index => $title) {
            $promotion = app(CafePromotionService::class)->createDraft($cafe, $owner, [
                'title' => $title,
                'starts_at' => now()->subMinutes(10 - $index)->toISOString(),
                'ends_at' => now()->addDays(10)->toISOString(),
            ]);
            $promotions[] = app(CafePromotionService::class)->activate($promotion, $owner);
        }

        app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'growth', BillingInterval::MONTHLY);
        $scheduled = $subscription->fresh();
        app(SubscriptionDowngradePromotionSelectionService::class)->saveSelection(
            $owner,
            (string) $scheduled->scheduled_plan_change_key,
            [(int) $promotions[1]->id],
        );
        $invoice = app(SubscriptionInvoiceEngine::class)->issue(
            $owner,
            'growth',
            BillingInterval::MONTHLY,
            'promo-downgrade-'.str()->random(16),
        );
        DB::table('subscription_invoices')->where('id', $invoice->id)->update([
            'cycle_key' => preg_replace('/\\:schedule\\:[0-9a-f-]{36}\\z/i', '', $invoice->cycle_key),
        ]);
        $invoice->refresh();
        $payment = $this->createPayment($invoice);
        $this->travelTo($periodEnd);

        $this->assertTrue(app(SubscriptionPaymentApplication::class)->apply($payment->id, [
            ...$this->settledStatus($payment),
            'gross_amount' => $invoice->total_amount.'.00',
            'settlement_time' => $periodEnd->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'transaction_id' => 'verified-downgrade-'.str()->random(12),
        ]));

        $this->assertSame($invoice->subscription_plan_price_id, $subscription->fresh()->subscription_plan_price_id);
        $this->assertSame(1, CafePromotion::query()->where('cafe_id', $cafe->id)
            ->where('status', CafePromotionStatus::ACTIVE->value)->count());
        $this->assertSame(2, CafePromotion::query()->where('cafe_id', $cafe->id)
            ->where('status', CafePromotionStatus::PAUSED->value)->count());
        $this->assertSame($promotions[0]->id, CafePromotion::query()
            ->where('cafe_id', $cafe->id)->where('status', CafePromotionStatus::ACTIVE->value)->value('id'));
        $this->assertDatabaseHas('platform_audit_logs', [
            'action' => 'subscription.downgrade.promotion_selection_skipped',
            'target_id' => (string) $payment->id,
        ]);
        $this->assertSame(2, DB::table('platform_audit_logs')->where('action', 'promotion.paused')
            ->where('metadata->reason_code', 'slot_limit')->count());
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'application_status' => SubscriptionPaymentApplicationStatus::APPLIED->value,
        ]);
    }

    public function test_verified_downgrade_keeps_owner_selected_promotion_and_clears_schedule_identity_atomically(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $cafe->forceFill(['is_open' => true])->save();
        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.promotional_slots' => true,
            'subscription_billing.invoice_expiration_minutes' => 10080,
        ]);
        DB::table('subscription_plan_features')->whereIn('subscription_plan_id', function ($query): void {
            $query->select('id')->from('subscription_plans')->whereIn('slug', ['growth', 'pro']);
        })->where('feature_code', SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value)->update(['is_implemented' => true]);
        $proPrice = SubscriptionPlanPrice::query()->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->where('billing_interval', 'monthly')->firstOrFail();
        $periodEnd = CarbonImmutable::instance(now())->utc()->addDays(2);
        $subscription = Subscription::factory()->for($cafe)->for($proPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => $periodEnd->subMonthNoOverflow(),
            'current_period_ends_at' => $periodEnd,
            'billing_anchor_day' => $periodEnd->day,
        ]);
        $promotions = [];
        foreach (['A', 'B', 'C'] as $title) {
            $promotion = app(CafePromotionService::class)->createDraft($cafe, $owner, [
                'title' => 'Pilihan '.$title,
                'starts_at' => now()->subMinute()->toISOString(),
                'ends_at' => now()->addDays(10)->toISOString(),
            ]);
            $promotions[] = app(CafePromotionService::class)->activate($promotion, $owner);
        }

        $scheduled = app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'growth', BillingInterval::MONTHLY);
        $scheduleKey = $scheduled->scheduled_plan_change_key;
        app(SubscriptionDowngradePromotionSelectionService::class)->saveSelection($owner, $scheduleKey, [(int) $promotions[1]->id]);
        $invoice = app(SubscriptionInvoiceEngine::class)->issue(
            $owner,
            'growth',
            BillingInterval::MONTHLY,
            'owner-selection-'.str()->random(16),
        );
        $this->assertStringContainsString(':schedule:'.$scheduleKey, $invoice->cycle_key);
        $payment = $this->createPayment($invoice);
        $providerStatus = [
            ...$this->settledStatus($payment),
            'gross_amount' => $invoice->total_amount.'.00',
            'settlement_time' => now()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'transaction_id' => 'selected-downgrade-'.str()->random(12),
        ];

        $this->assertTrue(app(SubscriptionPaymentApplication::class)->apply($payment->id, $providerStatus));
        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->fresh()->status);
        $this->assertSame($proPrice->id, $subscription->fresh()->subscription_plan_price_id);
        $this->assertSame($scheduleKey, $subscription->fresh()->scheduled_plan_change_key);
        $this->assertSame(3, CafePromotion::query()->where('cafe_id', $cafe->id)
            ->where('status', CafePromotionStatus::ACTIVE->value)->count());
        $this->assertSame(SubscriptionPaymentApplicationStatus::PENDING, $payment->fresh()->application_status);

        $this->travelTo($periodEnd);
        $this->assertTrue(app(SubscriptionPaymentApplication::class)->apply($payment->id, $providerStatus));

        $this->assertSame($invoice->subscription_plan_price_id, $subscription->fresh()->subscription_plan_price_id);
        $this->assertNull($subscription->fresh()->scheduled_subscription_plan_price_id);
        $this->assertNull($subscription->fresh()->scheduled_plan_change_at);
        $this->assertNull($subscription->fresh()->scheduled_plan_change_key);
        $this->assertSame(CafePromotionStatus::PAUSED, $promotions[0]->fresh()->status);
        $this->assertSame(CafePromotionStatus::ACTIVE, $promotions[1]->fresh()->status);
        $this->assertSame(CafePromotionStatus::PAUSED, $promotions[2]->fresh()->status);
        $this->assertDatabaseHas('platform_audit_logs', [
            'action' => 'subscription.downgrade.promotion_selection_applied',
            'target_id' => (string) $subscription->id,
        ]);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'application_status' => SubscriptionPaymentApplicationStatus::APPLIED->value,
        ]);
    }

    public function test_payment_for_replaced_schedule_cannot_apply_selection_from_the_new_schedule(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $cafe->forceFill(['is_open' => true])->save();
        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.promotional_slots' => true,
            'subscription_billing.invoice_expiration_minutes' => 10080,
        ]);
        DB::table('subscription_plan_features')->whereIn('subscription_plan_id', function ($query): void {
            $query->select('id')->from('subscription_plans')->whereIn('slug', ['growth', 'pro']);
        })->where('feature_code', SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value)->update(['is_implemented' => true]);
        $proPrice = SubscriptionPlanPrice::query()->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->where('billing_interval', 'monthly')->firstOrFail();
        $periodEnd = CarbonImmutable::instance(now())->utc()->addDays(2);
        $subscription = Subscription::factory()->for($cafe)->for($proPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => $periodEnd->subMonthNoOverflow(),
            'current_period_ends_at' => $periodEnd,
            'billing_anchor_day' => $periodEnd->day,
        ]);
        $promotions = [];
        foreach (['A', 'B', 'C'] as $title) {
            $promotion = app(CafePromotionService::class)->createDraft($cafe, $owner, [
                'title' => 'Jadwal '.$title,
                'starts_at' => now()->subMinute()->toISOString(),
                'ends_at' => now()->addDays(10)->toISOString(),
            ]);
            $promotions[] = app(CafePromotionService::class)->activate($promotion, $owner);
        }

        $oldSchedule = app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'growth', BillingInterval::MONTHLY);
        $oldScheduleKey = (string) $oldSchedule->scheduled_plan_change_key;
        $invoice = app(SubscriptionInvoiceEngine::class)->issue(
            $owner,
            'growth',
            BillingInterval::MONTHLY,
            'old-schedule-'.str()->random(16),
        );
        $payment = $this->createPayment($invoice);

        // Model a schedule replacement after an old invoice snapshot already exists.
        $newScheduleKey = (string) Str::uuid();
        DB::table('subscriptions')->where('id', $subscription->id)
            ->update(['scheduled_plan_change_key' => $newScheduleKey]);
        app(SubscriptionDowngradePromotionSelectionService::class)->saveSelection(
            $owner,
            $newScheduleKey,
            [(int) $promotions[1]->id],
        );

        $this->assertFalse(app(SubscriptionPaymentApplication::class)->apply($payment->id, [
            ...$this->settledStatus($payment),
            'gross_amount' => $invoice->total_amount.'.00',
            'settlement_time' => now()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'transaction_id' => 'stale-schedule-'.str()->random(12),
        ]));

        $subscription->refresh();
        $this->assertSame($newScheduleKey, $subscription->scheduled_plan_change_key);
        $this->assertSame($proPrice->id, $subscription->subscription_plan_price_id);
        $this->assertSame(3, CafePromotion::query()->where('cafe_id', $cafe->id)
            ->where('status', CafePromotionStatus::ACTIVE->value)->count());
        $this->assertDatabaseHas('subscription_downgrade_promotion_selections', [
            'subscription_id' => $subscription->id,
            'schedule_key' => $newScheduleKey,
            'cafe_promotion_id' => $promotions[1]->id,
            'deselected_at' => null,
        ]);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'status' => SubscriptionPaymentStatus::SUCCESSFUL->value,
            'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED->value,
            'failure_code' => 'schedule_identity_mismatch',
        ]);
        $this->assertDatabaseHas('platform_audit_logs', [
            'action' => 'subscription.payment.schedule_identity_mismatch',
            'target_id' => (string) $payment->id,
            'metadata->invoice_schedule_key' => $oldScheduleKey,
            'metadata->current_schedule_key' => $newScheduleKey,
        ]);
    }

    public function test_verified_settlement_uses_status_api_and_applies_subscription_once(): void
    {
        Http::preventStrayRequests();
        [$owner, $cafe] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($this->settledStatus($payment), 200),
        ]);
        $payload = $this->notification($payment, $this->signature($payment, '149000.00'));

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $payload)->assertOk();
        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $payload)->assertOk();

        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::PAID->value,
            'paid_at' => '2026-12-12 03:00:00',
        ]);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'status' => SubscriptionPaymentStatus::SUCCESSFUL->value,
            'application_status' => SubscriptionPaymentApplicationStatus::APPLIED->value,
            'provider_amount' => 149000,
            'provider_currency' => 'IDR',
        ]);
        $subscription = DB::table('subscriptions')->where('cafe_id', $cafe->id)->first();
        $this->assertSame(SubscriptionStatus::ACTIVE->value, $subscription->status);
        $this->assertSame('2026-12-12 03:00:00', $subscription->current_period_starts_at);
        $this->assertSame($subscription->id, $payment->fresh()->applied_subscription_id);
        $this->assertSame(1, SubscriptionWebhookEvent::query()->count());
        $this->assertSame(1, PlatformAuditLog::query()->where('action', 'subscription.payment.verified_and_applied')->count());
        Http::assertSentCount(1);
    }

    public function test_settled_amount_mismatch_is_recorded_for_reconciliation_without_activation(): void
    {
        Http::preventStrayRequests();
        [$owner, $cafe] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($this->settledStatus($payment, [
                'gross_amount' => '150000.00',
            ]), 200),
        ]);

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $this->notification(
            $payment,
            $this->signature($payment, '149000.00'),
        ))->assertOk();

        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'status' => SubscriptionPaymentStatus::SUCCESSFUL->value,
            'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED->value,
            'provider_amount' => 150000,
        ]);
        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED->value,
        ]);
        $this->assertDatabaseHas('subscriptions', ['cafe_id' => $cafe->id, 'status' => SubscriptionStatus::PENDING_PAYMENT->value]);
    }

    public function test_settlement_without_provider_settlement_time_is_not_applied_using_transaction_time(): void
    {
        Http::preventStrayRequests();
        [$owner, $cafe] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        $providerStatus = $this->settledStatus($payment, [
            'transaction_time' => now()->subMinutes(30)->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
        ]);
        unset($providerStatus['settlement_time']);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($providerStatus, 200),
        ]);

        $this->postJson(route('api.webhooks.midtrans.subscriptions'), $this->notification(
            $payment,
            $this->signature($payment, '149000.00'),
        ))->assertOk();

        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'status' => SubscriptionPaymentStatus::RECONCILIATION_REQUIRED->value,
            'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED->value,
            'failure_code' => 'provider_data_mismatch',
            'verified_at' => null,
        ]);
        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED->value,
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'cafe_id' => $cafe->id,
            'status' => SubscriptionStatus::PENDING_PAYMENT->value,
        ]);
    }

    public function test_reconciliation_applies_a_settlement_when_the_webhook_was_not_received(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($this->settledStatus($payment), 200),
        ]);

        $result = app(SubscriptionPaymentReconciler::class)->run(10);

        $this->assertSame(['checked' => 1, 'applied' => 1, 'deferred' => 0, 'review' => 0], $result);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'application_status' => SubscriptionPaymentApplicationStatus::APPLIED->value,
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'cafe_id' => $cafe->id,
            'status' => SubscriptionStatus::ACTIVE->value,
        ]);
        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::PAID->value,
        ]);
    }

    public function test_reconciliation_applies_existing_settlement_when_new_billing_is_disabled(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($this->settledStatus($payment), 200),
        ]);
        config(['subscription_billing.enabled' => false]);

        $result = app(SubscriptionPaymentReconciler::class)->run(10);

        $this->assertSame(['checked' => 1, 'applied' => 1, 'deferred' => 0, 'review' => 0], $result);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'application_status' => SubscriptionPaymentApplicationStatus::APPLIED->value,
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'cafe_id' => $cafe->id,
            'status' => SubscriptionStatus::ACTIVE->value,
        ]);
        $this->assertDatabaseHas('subscription_invoices', [
            'id' => $invoice->id,
            'status' => SubscriptionInvoiceStatus::PAID->value,
        ]);
    }

    public function test_owner_cannot_read_another_cafes_invoice_and_other_roles_cannot_issue_invoices(): void
    {
        [$ownerA] = $this->ownerWithCafe();
        [$ownerB] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($ownerA);

        $this->actingAs($ownerB)->getJson(route('owner.subscription.invoices.show', $invoice->id))->assertNotFound();

        $visitor = User::factory()->create(['role' => 'visitor', 'email_verified_at' => now()]);
        $this->actingAs($visitor)->postJson(route('owner.subscription.invoices.store'), [
            'plan_slug' => 'starter',
            'billing_interval' => 'monthly',
            'idempotency_key' => 'role-visitor-billing-test',
        ])->assertForbidden();
        $this->assertDatabaseCount('subscription_invoices', 1);
    }

    public function test_subscription_financial_rows_cannot_be_deleted_through_models(): void
    {
        [$owner] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $payment = $this->createPayment($invoice);

        try {
            $payment->delete();
            $this->fail('Payment ledger rows are retained.');
        } catch (\LogicException) {
            $this->assertModelExists($payment);
        }

        try {
            $invoice->delete();
            $this->fail('Invoice ledger rows are retained.');
        } catch (\LogicException) {
            $this->assertModelExists($invoice);
        }

        try {
            DB::table('subscription_invoices')->where('id', $invoice->id)->delete();
            $this->fail('A foreign key must protect an invoice with payment attempts.');
        } catch (QueryException) {
            $this->assertDatabaseHas('subscription_invoices', ['id' => $invoice->id]);
        }
    }

    public function test_financial_migrations_refuse_rollback_when_history_exists(): void
    {
        [$owner] = $this->ownerWithCafe();
        $invoice = $this->createInvoice($owner);
        $this->createPayment($invoice);
        DB::table('subscription_webhook_events')->insert([
            'provider' => 'midtrans',
            'event_fingerprint' => hash('sha256', 'rollback-guard-event'),
            'verification_status' => 'verified',
            'processing_status' => 'processed',
            'received_at' => now()->utc(),
            'processed_at' => now()->utc(),
            'created_at' => now()->utc(),
            'updated_at' => now()->utc(),
        ]);

        foreach ([
            '2026_12_12_094346_create_subscription_webhook_events_table.php' => 'subscription_webhook_events',
            '2026_12_12_094345_create_subscription_payments_table.php' => 'subscription_payments',
            '2026_12_12_094344_create_subscription_invoices_table.php' => 'subscription_invoices',
        ] as $migrationFile => $table) {
            $migration = require database_path('migrations/'.$migrationFile);

            try {
                $migration->down();
                $this->fail('A populated financial ledger must reject destructive rollback.');
            } catch (\RuntimeException) {
                $this->assertTrue(Schema::hasTable($table));
            }
        }
    }

    private function ownerWithCafe(): array
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'deactivated_at' => null,
            'email_verified_at' => now(),
        ]);
        $cafe = Cafe::factory()->create([
            'owner_id' => $owner->id,
            'verification_status' => 'approved',
            'suspended_at' => null,
            'archived_at' => null,
        ]);

        return [$owner, $cafe];
    }

    private function createInvoice(User $owner): SubscriptionInvoice
    {
        $response = $this->actingAs($owner)->postJson(route('owner.subscription.invoices.store'), [
            'plan_slug' => 'starter',
            'billing_interval' => 'monthly',
            'idempotency_key' => 'invoice-'.str()->random(20),
        ]);
        $response->assertCreated();

        return SubscriptionInvoice::query()->findOrFail($response->json('invoice.id'));
    }

    private function createPayment(
        SubscriptionInvoice $invoice,
        SubscriptionPaymentStatus $status = SubscriptionPaymentStatus::PENDING,
    ): SubscriptionPayment {
        $payment = new SubscriptionPayment;
        $payment->forceFill([
            'subscription_invoice_id' => $invoice->id,
            'reference' => 'SP-'.str()->ulid(),
            'provider' => 'midtrans',
            'provider_order_id' => 'CF'.str()->ulid(),
            'idempotency_key' => hash('sha256', 'test-payment-'.$invoice->id.'-'.str()->ulid()),
            'payment_method' => 'qris',
            'currency' => 'IDR',
            'amount' => $invoice->total_amount,
            'status' => $status,
            'application_status' => SubscriptionPaymentApplicationStatus::PENDING,
            'expires_at' => $invoice->expires_at,
        ])->save();

        return $payment->refresh();
    }

    private function captureQueryException(callable $operation): QueryException
    {
        try {
            $operation();
        } catch (QueryException $exception) {
            return $exception;
        }

        $this->fail('The disposable database should have rejected the invalid query.');
    }

    /** @return array<string, mixed> */
    private function notification(SubscriptionPayment $payment, string $signature): array
    {
        return [
            'order_id' => $payment->provider_order_id,
            'status_code' => '200',
            'gross_amount' => '149000.00',
            'signature_key' => $signature,
            'transaction_id' => 'midtrans-txn-'.$payment->id,
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'currency' => 'IDR',
            'settlement_time' => '2026-12-12 10:00:00',
            'transaction_time' => '2026-12-12 09:59:00',
            'fraud_status' => 'accept',
        ];
    }

    /** @return array<string, mixed> */
    private function settledStatus(?SubscriptionPayment $payment = null, array $overrides = []): array
    {
        return array_merge([
            'order_id' => $payment?->provider_order_id ?? 'not-used',
            'status_code' => '200',
            'gross_amount' => '149000.00',
            'transaction_status' => 'settlement',
            'transaction_id' => 'midtrans-txn-'.$payment?->id,
            'payment_type' => 'qris',
            'currency' => 'IDR',
            'settlement_time' => '2026-12-12 10:00:00',
            'transaction_time' => '2026-12-12 09:59:00',
            'fraud_status' => 'accept',
        ], $overrides);
    }

    private function signature(
        SubscriptionPayment $payment,
        string $grossAmount,
        string $secret = 'SB-test-signature-secret',
    ): string {
        return hash('sha512', $payment->provider_order_id.'200'.$grossAmount.$secret);
    }
}

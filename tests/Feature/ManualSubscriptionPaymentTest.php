<?php

namespace Tests\Feature;

use App\Contracts\SubscriptionPaymentGateway;
use App\Enums\BillingInterval;
use App\Enums\SubscriptionInvoiceStatus;
use App\Models\Cafe;
use App\Models\ManualSubscriptionPaymentSubmission;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSubscriptionReceivingAccount;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\ApplyVerifiedManualSubscriptionPayments;
use App\Services\ManualSubscriptionPayments;
use App\Services\Payments\MidtransSnapGateway;
use App\Services\SubscriptionInvoiceEngine;
use App\Services\SubscriptionPaymentApplication;
use App\Services\SubscriptionPaymentReconciler;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ManualSubscriptionPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        config(['subscription_billing.enabled' => true, 'subscription_billing.manual_payments_enabled' => true, 'subscription_billing.tax_rate_basis_points' => 0, 'subscription_billing.midtrans.server_key' => 'test-only-placeholder', 'subscription_billing.midtrans.live_payments_enabled' => false]);
        Storage::fake('subscription-payments');
    }

    public function test_manual_payment_is_disabled_by_default_and_owner_endpoint_fails_closed(): void
    {
        [$owner, $invoice] = $this->invoice();
        config(['subscription_billing.manual_payments_enabled' => false]);
        $this->actingAs($owner)->getJson(route('owner.subscription.invoices.manual-payment.show', $invoice))->assertNotFound();
        $this->assertDatabaseCount('manual_subscription_payment_submissions', 0);
    }

    public function test_unexpected_midtrans_http_request_fails_closed_in_automated_tests(): void
    {
        $payment = new SubscriptionPayment;
        $payment->forceFill(['payment_method' => 'qris', 'amount' => 149000, 'provider_order_id' => 'CFM-SYNTHETIC-TEST']);
        $this->expectException(StrayRequestException::class);
        app(MidtransSnapGateway::class)->createCheckout($payment, [
            'invoice_number' => 'CF-SYNTHETIC-TEST',
            'plan_name_snapshot' => 'Starter',
            'billing_interval' => 'monthly',
            'expires_at' => now()->addHour()->utc()->toISOString(),
        ]);
    }

    public function test_manual_period_application_command_is_disabled_by_default(): void
    {
        $this->assertFalse((bool) config('subscription_billing.manual_period_application_enabled', false));
        $this->artisan('subscriptions:apply-verified-manual-payments')->assertExitCode(1);
        $this->assertSame(0, SubscriptionPayment::query()->count());
    }

    public function test_manual_gate_allows_invoice_issuance_without_enabling_midtrans_live_payments(): void
    {
        config(['subscription_billing.manual_payments_enabled' => true, 'subscription_billing.midtrans.is_production' => true, 'subscription_billing.midtrans.live_payments_enabled' => false]);
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        Cafe::factory()->create(['owner_id' => $owner->id, 'verification_status' => 'approved', 'suspended_at' => null, 'archived_at' => null]);
        $this->account();
        $invoice = app(SubscriptionInvoiceEngine::class)->issue($owner, 'starter', BillingInterval::MONTHLY, 'm2-prod-manual-'.str()->random(12));
        $this->assertNotNull($invoice->id);
        $gateway = \Mockery::mock(SubscriptionPaymentGateway::class);
        $gateway->shouldNotReceive('createCheckout');
        $this->app->instance(SubscriptionPaymentGateway::class, $gateway);
        $this->actingAs($owner)->postJson(route('owner.subscription.invoices.payments.store', $invoice), [
            'payment_method' => 'qris', 'idempotency_key' => '00000000-0000-4000-8000-000000000001',
        ])->assertStatus(503);
        $this->assertSame(0, SubscriptionPayment::query()->count());
    }

    public function test_admin_management_requires_totp_password_confirmation_and_denies_other_roles(): void
    {
        $url = route('admin.monetization.manual-payments.accounts.store');
        $payload = ['bank_name' => 'Bank Uji', 'account_number' => '1234567890', 'account_holder_name' => 'Synthetic', 'instructions' => 'Transfer with invoice reference.', 'is_active' => true, 'reason' => 'Provision test account safely'];
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post($url, $payload)->assertRedirect(route('admin.login'));
        $this->actingAsAdmin($admin)->post($url, $payload)->assertRedirect(route('password.confirm'));
        foreach (['owner', 'cashier', 'visitor'] as $role) {
            $response = $this->actingAs(User::factory()->create(['role' => $role]))->post($url, $payload);
            $this->assertFalse($response->isSuccessful());
        }
        $this->assertDatabaseCount('platform_subscription_receiving_accounts', 0);
    }

    public function test_admin_can_create_encrypted_receiving_account_with_audit_and_step_up(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.monetization.manual-payments.accounts.store'), [
                'bank_name' => 'Bank Uji', 'account_number' => '1234567890', 'account_holder_name' => 'CafeFinder Synthetic',
                'instructions' => 'Cantumkan nomor invoice pada berita transfer.', 'is_active' => true, 'reason' => 'Akun uji untuk pembayaran manual',
            ])->assertSessionHasNoErrors();
        $account = PlatformSubscriptionReceivingAccount::query()->firstOrFail();
        $this->assertSame('1234567890', $account->account_number);
        $this->assertStringNotContainsString('1234567890', $account->getRawOriginal('account_number'));
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'manual_subscription.receiving_account.created', 'actor_id' => $admin->id]);
    }

    public function test_owner_submission_keeps_account_snapshot_and_proof_private_and_other_tenant_is_denied(): void
    {
        [$owner, $invoice, $cafe] = $this->invoice();
        $account = $this->account();
        $this->actingAs($owner)->getJson(route('owner.subscription.invoices.manual-payment.show', $invoice))
            ->assertOk()->assertJsonPath('accounts.0.accountNumber', '1234567890');
        $response = $this->actingAs($owner)->post(route('owner.subscription.invoices.manual-payment.store', $invoice), [
            'receiving_account_id' => $account->id, 'transfer_reference' => 'SYNTH-TRF-9988', 'transfer_date' => now()->toDateString(),
            'transferred_amount' => $invoice->total_amount, 'proof' => UploadedFile::fake()->image('proof.png'),
        ]);
        $response->assertCreated()->assertJsonPath('submission.status', 'pending_verification');
        $submission = ManualSubscriptionPaymentSubmission::query()->firstOrFail();
        $this->assertSame('1234567890', $submission->account_number_snapshot);
        Storage::disk('subscription-payments')->assertExists($submission->proof_key);
        $this->get(route('owner.subscription.manual-payments.proof', $submission))->assertOk();
        $other = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        $this->actingAs($other)->get(route('owner.subscription.manual-payments.proof', $submission))->assertNotFound();
        $account->forceFill(['is_active' => false])->save();
        $this->assertSame('1234567890', $submission->fresh()->account_number_snapshot);
        $this->assertSame($cafe->id, $submission->cafe_id);
    }

    public function test_amount_mismatch_and_invalid_proof_are_rejected_without_ledger_records(): void
    {
        [$owner, $invoice] = $this->invoice();
        $account = $this->account();
        $base = ['receiving_account_id' => $account->id, 'transfer_reference' => 'SYNTH-TRF-22', 'transfer_date' => now()->toDateString()];
        $this->actingAs($owner)->postJson(route('owner.subscription.invoices.manual-payment.store', $invoice), [...$base, 'transferred_amount' => $invoice->total_amount + 1, 'proof' => UploadedFile::fake()->image('proof.png')])->assertUnprocessable();
        $this->post(route('owner.subscription.invoices.manual-payment.store', $invoice), [...$base, 'transferred_amount' => $invoice->total_amount, 'proof' => UploadedFile::fake()->create('bad.exe', 20, 'application/x-msdownload')])->assertSessionHasErrors('proof');
        $this->assertDatabaseCount('subscription_payments', 0);
        $this->assertDatabaseCount('manual_subscription_payment_submissions', 0);
        $this->assertCount(0, Storage::disk('subscription-payments')->allFiles('subscription-payment-proofs'));
    }

    public function test_admin_approval_requires_independent_bank_check_and_applies_once_through_existing_ledger(): void
    {
        [$owner, $invoice] = $this->invoice();
        $submission = $this->submit($owner, $invoice);
        $snapshot = [$invoice->total_amount, $invoice->subscription_plan_price_id, $invoice->period_starts_at?->getTimestamp(), $invoice->period_ends_at?->getTimestamp()];
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $url = route('admin.monetization.manual-payments.approve', $submission);
        $base = ['reason' => 'Transfer bank telah diverifikasi pada rekening platform', 'bank_transaction_reference' => 'BANK-TXN-001'];
        $this->post($url, [...$base, 'bank_transaction_verified' => false])->assertSessionHasErrors('bank_transaction_verified');
        $this->post($url, [...$base, 'bank_transaction_verified' => true])->assertSessionHasNoErrors();
        $this->assertSame('approved', $submission->fresh()->status);
        $this->assertSame('paid', $invoice->fresh()->status->value);
        $this->assertSame('successful', $submission->payment->fresh()->status->value);
        $this->assertSame('applied', $submission->payment->fresh()->application_status->value);
        $freshInvoice = $invoice->fresh();
        $this->assertSame($snapshot, [$freshInvoice->total_amount, $freshInvoice->subscription_plan_price_id, $freshInvoice->period_starts_at?->getTimestamp(), $freshInvoice->period_ends_at?->getTimestamp()]);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'manual_subscription.payment.approved', 'actor_id' => $admin->id]);
        $this->post($url, [...$base, 'bank_transaction_verified' => true])->assertSessionHasErrors('submission');
        $this->assertSame(1, SubscriptionPayment::query()->where('provider_transaction_id', 'BANK-TXN-001')->count());
    }

    public function test_rejection_preserves_evidence_and_allows_invoice_to_be_resubmitted(): void
    {
        [$owner, $invoice] = $this->invoice();
        $submission = $this->submit($owner, $invoice);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.monetization.manual-payments.reject', $submission), ['reason' => 'Referensi transfer tidak cocok dengan mutasi rekening'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $submission->fresh()->status);
        $this->assertSame('failed', $submission->payment->fresh()->status->value);
        $new = $this->submit($owner, $invoice);
        $this->assertNotSame($submission->id, $new->id);
        $this->assertSame(2, ManualSubscriptionPaymentSubmission::query()->count());
    }

    public function test_duplicate_verified_bank_transaction_is_rejected_and_invoice_snapshot_is_unchanged(): void
    {
        [$ownerA, $invoiceA] = $this->invoice();
        [$ownerB, $invoiceB] = $this->invoice();
        $account = $this->account();
        $submissionA = $this->submit($ownerA, $invoiceA, $account);
        $submissionB = $this->submit($ownerB, $invoiceB, $account);
        $snapshot = [$invoiceB->total_amount, $invoiceB->subscription_plan_price_id, $invoiceB->period_starts_at?->getTimestamp(), $invoiceB->period_ends_at?->getTimestamp()];
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $payload = ['reason' => 'Bank menunjukkan transaksi telah diterima', 'bank_transaction_reference' => 'UNIQUE-BANK-0001', 'bank_transaction_verified' => true];
        $this->post(route('admin.monetization.manual-payments.approve', $submissionA), $payload)->assertSessionHasNoErrors();
        $this->post(route('admin.monetization.manual-payments.approve', $submissionB), $payload)->assertSessionHasErrors('bank_transaction_reference');
        $this->assertSame($snapshot, [$invoiceB->fresh()->total_amount, $invoiceB->fresh()->subscription_plan_price_id, $invoiceB->fresh()->period_starts_at?->getTimestamp(), $invoiceB->fresh()->period_ends_at?->getTimestamp()]);
        $this->assertSame('pending_verification', $submissionB->fresh()->status);
    }

    public function test_gateway_checkout_does_not_reuse_manual_pending_attempt(): void
    {
        [$owner, $invoice] = $this->invoice();
        $this->submit($owner, $invoice);
        $this->actingAs($owner)->postJson(route('owner.subscription.invoices.payments.store', $invoice), [
            'payment_method' => 'qris', 'idempotency_key' => 'gateway-after-manual-001',
        ])->assertUnprocessable()->assertJsonValidationErrors('invoice');
    }

    public function test_gateway_reconciliation_never_sends_manual_attempt_to_midtrans(): void
    {
        [$owner, $invoice] = $this->invoice();
        $this->submit($owner, $invoice);
        $gateway = \Mockery::mock(SubscriptionPaymentGateway::class);
        $gateway->shouldNotReceive('transactionStatus');
        $this->app->instance(SubscriptionPaymentGateway::class, $gateway);
        $result = app(SubscriptionPaymentReconciler::class)->run();
        $this->assertSame(0, $result['checked']);
        $this->assertSame('pending', SubscriptionPayment::query()->firstOrFail()->status->value);
    }

    public function test_prepaid_future_renewal_uses_internal_application_at_period_boundary(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        $cafe = Cafe::factory()->create(['owner_id' => $owner->id, 'verification_status' => 'approved', 'suspended_at' => null, 'archived_at' => null]);
        $price = SubscriptionPlan::query()->where('slug', 'starter')->firstOrFail()->prices()->where('billing_interval', 'monthly')->firstOrFail();
        $periodEnd = now()->utc()->addMinutes(30)->startOfSecond();
        $subscription = new Subscription;
        $subscription->forceFill([
            'cafe_id' => $cafe->id,
            'subscription_plan_price_id' => $price->id,
            'status' => 'active',
            'current_period_starts_at' => $periodEnd->copy()->subMonthNoOverflow(),
            'current_period_ends_at' => $periodEnd,
            'billing_anchor_day' => $periodEnd->day,
            'cancel_at_period_end' => false,
        ])->save();
        $invoice = app(SubscriptionInvoiceEngine::class)->issue($owner, 'starter', BillingInterval::MONTHLY, 'm2-renewal-'.str()->random(12));
        $submission = $this->submit($owner, $invoice);
        $admin = User::factory()->create(['role' => 'admin']);
        app(ManualSubscriptionPayments::class)->approve($admin, $submission, 'Synthetic bank transaction confirmed', 'BANK-FUTURE-RENEWAL', true, app(SubscriptionPaymentApplication::class));
        $this->assertSame('pending', $submission->payment->fresh()->application_status->value);
        $this->assertTrue($invoice->period_starts_at->greaterThan(now()));
        $this->travelTo($periodEnd);
        config(['subscription_billing.manual_period_application_enabled' => true]);
        $result = app(ApplyVerifiedManualSubscriptionPayments::class)->run();
        $this->assertSame(1, $result['applied']);
        $this->assertSame('applied', $submission->payment->fresh()->application_status->value);
        $this->assertTrue($subscription->fresh()->current_period_ends_at->greaterThan($periodEnd));
        $this->assertSame($price->id, $subscription->fresh()->subscription_plan_price_id);
        $appliedPeriodEnd = $subscription->fresh()->current_period_ends_at->getTimestamp();
        $repeat = app(ApplyVerifiedManualSubscriptionPayments::class)->run();
        $this->assertSame(0, $repeat['checked']);
        $this->assertSame($appliedPeriodEnd, $subscription->fresh()->current_period_ends_at->getTimestamp());
        $this->assertSame(1, PlatformAuditLog::query()->where('action', 'subscription.payment.verified_and_applied')->count());
    }

    public function test_duplicate_manual_submission_and_cross_owner_invoice_access_are_rejected(): void
    {
        [$owner, $invoice] = $this->invoice();
        $this->account();
        $this->actingAs(User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]))
            ->getJson(route('owner.subscription.invoices.manual-payment.show', $invoice))->assertNotFound();
        $this->submit($owner, $invoice);
        $account = PlatformSubscriptionReceivingAccount::query()->firstOrFail();
        $this->actingAs($owner)->postJson(route('owner.subscription.invoices.manual-payment.store', $invoice), [
            'receiving_account_id' => $account->id, 'transfer_reference' => 'SYNTH-SECOND-01',
            'transfer_date' => now()->toDateString(), 'transferred_amount' => $invoice->total_amount,
            'proof' => UploadedFile::fake()->image('second.png'),
        ])->assertUnprocessable()->assertJsonValidationErrors('invoice');
        $this->assertDatabaseCount('manual_subscription_payment_submissions', 1);
    }

    public function test_audit_failure_rolls_back_manual_approval_and_financial_application(): void
    {
        [$owner, $invoice] = $this->invoice();
        $submission = $this->submit($owner, $invoice);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($admin)->withSession(['auth.password_confirmed_at' => time()]);
        DB::listen(function ($query): void {
            if (str_contains(strtolower($query->sql), 'platform_audit_logs')
                && in_array('manual_subscription.payment.approved', $query->bindings, true)) {
                throw new \RuntimeException('synthetic audit persistence failure');
            }
        });
        try {
            app(ManualSubscriptionPayments::class)->approve($admin, $submission, 'Verified transaction in synthetic bank record', 'BANK-TXN-ROLLBACK', true, app(SubscriptionPaymentApplication::class));
            $this->fail('The synthetic audit failure should abort approval.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('synthetic audit persistence failure', $exception->getMessage());
        }
        $this->assertSame('pending_verification', $submission->fresh()->status);
        $this->assertSame('pending', $submission->payment->fresh()->status->value);
        $this->assertSame(SubscriptionInvoiceStatus::ISSUED, $invoice->fresh()->status);
        $this->assertDatabaseMissing('subscription_payments', ['provider_transaction_id' => 'BANK-TXN-ROLLBACK']);
    }

    private function invoice(): array
    {
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        $cafe = Cafe::factory()->create(['owner_id' => $owner->id, 'verification_status' => 'approved', 'suspended_at' => null, 'archived_at' => null]);
        $invoice = app(SubscriptionInvoiceEngine::class)->issue($owner, 'starter', BillingInterval::MONTHLY, 'm2-'.str()->random(24));

        return [$owner, $invoice, $cafe];
    }

    private function account(): PlatformSubscriptionReceivingAccount
    {
        $actor = User::factory()->create(['role' => 'admin']);

        return app(ManualSubscriptionPayments::class)->createAccount($actor, [
            'bank_name' => 'Bank Uji', 'account_number' => '1234567890', 'account_holder_name' => 'CafeFinder Synthetic',
            'instructions' => 'Cantumkan nomor invoice.', 'is_active' => true,
        ], 'Akun uji untuk transfer manual');
    }

    private function submit(User $owner, SubscriptionInvoice $invoice, ?PlatformSubscriptionReceivingAccount $account = null): ManualSubscriptionPaymentSubmission
    {
        $account ??= $this->account();
        $response = $this->actingAs($owner)->postJson(route('owner.subscription.invoices.manual-payment.store', $invoice), [
            'receiving_account_id' => $account->id,
            'transfer_reference' => 'SYNTH-'.str()->random(10),
            'transfer_date' => now()->toDateString(),
            'transferred_amount' => $invoice->total_amount,
            'proof' => UploadedFile::fake()->image('proof.png'),
        ]);
        $response->assertCreated();

        return ManualSubscriptionPaymentSubmission::query()->findOrFail($response->json('submission.id'));
    }
}

<?php

namespace App\Services;

use App\Contracts\SubscriptionPaymentGateway;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Models\Cafe;
use App\Models\PlatformAuditLog;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SubscriptionPaymentCheckout
{
    public function __construct(private readonly SubscriptionPaymentGateway $gateway) {}

    /** @return array<string, mixed> */
    public function start(User $authenticatedOwner, int $invoiceId, string $method, string $requestKey): array
    {
        $this->assertCheckoutEnabled();
        if (! in_array($method, ['qris', 'virtual_account'], true)) {
            throw ValidationException::withMessages(['payment_method' => 'Pilih QRIS atau Virtual Account.']);
        }

        $ownerCafeId = Cafe::query()->where('owner_id', $authenticatedOwner->id)->value('id');
        if ($ownerCafeId === null) {
            abort(404);
        }
        $idempotencyKey = hash('sha256', $invoiceId.'|'.$requestKey);
        $createProviderCheckout = false;

        $payment = DB::transaction(function () use ($authenticatedOwner, $invoiceId, $method, $ownerCafeId, $idempotencyKey, &$createProviderCheckout): ?SubscriptionPayment {
            $owner = User::query()->lockForUpdate()->findOrFail($authenticatedOwner->id);
            if ($owner->role !== 'owner' || $owner->deactivated_at !== null || ! $owner->hasVerifiedEmail()) {
                abort(403);
            }

            $cafe = Cafe::query()->whereKey($ownerCafeId)->where('owner_id', $owner->id)->lockForUpdate()->firstOrFail();
            $invoice = SubscriptionInvoice::query()->where('cafe_id', $cafe->id)->lockForUpdate()->findOrFail($invoiceId);
            $existingIdempotent = SubscriptionPayment::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existingIdempotent instanceof SubscriptionPayment) {
                return $existingIdempotent;
            }

            if ($invoice->status !== SubscriptionInvoiceStatus::ISSUED
                || $invoice->expires_at->lessThanOrEqualTo(now()->addMinute())) {
                if ($invoice->status === SubscriptionInvoiceStatus::ISSUED
                    && $invoice->expires_at->lessThanOrEqualTo(now()->addMinute())) {
                    $invoice->forceFill(['status' => SubscriptionInvoiceStatus::EXPIRED])->save();

                    return null;
                }
                throw ValidationException::withMessages(['invoice' => 'Invoice tidak lagi dapat dibayar.']);
            }

            $activeAttempt = SubscriptionPayment::query()
                ->where('subscription_invoice_id', $invoice->id)
                ->whereIn('status', [
                    SubscriptionPaymentStatus::CREATING->value,
                    SubscriptionPaymentStatus::PENDING->value,
                    SubscriptionPaymentStatus::RECONCILIATION_REQUIRED->value,
                ])
                ->orderBy('id')
                ->first();
            if ($activeAttempt instanceof SubscriptionPayment) {
                if ($activeAttempt->provider === 'manual_bank_transfer') {
                    throw ValidationException::withMessages(['invoice' => 'Invoice ini memiliki transfer manual yang menunggu verifikasi.']);
                }

                return $activeAttempt;
            }

            $ulid = (string) Str::ulid();
            $payment = new SubscriptionPayment;
            $payment->forceFill([
                'subscription_invoice_id' => $invoice->id,
                'reference' => 'SP-'.$ulid,
                'provider' => 'midtrans',
                'provider_order_id' => 'CF'.$ulid,
                'idempotency_key' => $idempotencyKey,
                'payment_method' => $method,
                'currency' => 'IDR',
                'amount' => $invoice->total_amount,
                'status' => SubscriptionPaymentStatus::CREATING,
                'application_status' => SubscriptionPaymentApplicationStatus::PENDING,
                'expires_at' => $invoice->expires_at,
            ])->save();
            $createProviderCheckout = true;
            PlatformAuditLog::query()->create([
                'actor_id' => $owner->id,
                'action' => 'subscription.payment_attempt.created',
                'target_type' => SubscriptionPayment::class,
                'target_id' => (string) $payment->id,
                'metadata' => [
                    'invoice_id' => $invoice->id,
                    'method' => $method,
                    'currency' => 'IDR',
                    'amount_rupiah' => $payment->amount,
                ],
            ]);

            return $payment;
        }, attempts: 3);

        if (! $payment instanceof SubscriptionPayment) {
            throw ValidationException::withMessages(['invoice' => 'Invoice sudah kedaluwarsa dan tidak dapat digunakan untuk checkout.']);
        }

        if (! $createProviderCheckout || $payment->status !== SubscriptionPaymentStatus::CREATING) {
            return $this->present($payment);
        }

        $invoice = $payment->invoice()->firstOrFail();
        $result = $this->gateway->createCheckout($payment, [
            'invoice_number' => $invoice->invoice_number,
            'plan_name_snapshot' => $invoice->plan_name_snapshot,
            'billing_interval' => $invoice->billing_interval->value,
            'expires_at' => $invoice->expires_at->toISOString(),
        ]);

        $payment = DB::transaction(function () use ($payment, $result, $authenticatedOwner): SubscriptionPayment {
            $locked = SubscriptionPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($locked->status !== SubscriptionPaymentStatus::CREATING) {
                return $locked;
            }

            if ($result->accepted) {
                $locked->forceFill([
                    'status' => SubscriptionPaymentStatus::PENDING,
                    'checkout_url' => $result->checkoutUrl,
                    'failure_code' => null,
                ])->save();
            } else {
                $locked->forceFill([
                    'status' => $result->ambiguous
                        ? SubscriptionPaymentStatus::RECONCILIATION_REQUIRED
                        : SubscriptionPaymentStatus::FAILED,
                    'failure_code' => $result->failureCode,
                ])->save();
            }

            PlatformAuditLog::query()->create([
                'actor_id' => $authenticatedOwner->id,
                'action' => $result->accepted
                    ? 'subscription.payment_attempt.provider_checkout_created'
                    : 'subscription.payment_attempt.provider_checkout_failed',
                'target_type' => SubscriptionPayment::class,
                'target_id' => (string) $locked->id,
                'metadata' => ['status' => $locked->status->value, 'failure_code' => $locked->failure_code],
            ]);

            return $locked->refresh();
        }, attempts: 3);

        return $this->present($payment);
    }

    public function invoiceForOwner(User $owner, int $invoiceId): SubscriptionInvoice
    {
        return SubscriptionInvoice::query()
            ->whereHas('cafe', fn ($query) => $query->where('owner_id', $owner->id))
            ->findOrFail($invoiceId);
    }

    /** @return array<string, mixed> */
    public function present(SubscriptionPayment $payment): array
    {
        return [
            'reference' => $payment->reference,
            'status' => $payment->status->value,
            'applicationStatus' => $payment->application_status->value,
            'paymentMethod' => $payment->payment_method,
            'amount' => (string) $payment->amount,
            'currency' => $payment->currency,
            'checkoutUrl' => $payment->checkout_url,
            'expiresAt' => $payment->expires_at?->toISOString(),
        ];
    }

    private function assertCheckoutEnabled(): void
    {
        if (! config('subscription_billing.enabled')) {
            abort(503, 'Subscription billing belum diaktifkan.');
        }

        $serverKey = config('subscription_billing.midtrans.server_key');
        if (! is_string($serverKey) || $serverKey === '') {
            abort(503, 'Gateway pembayaran belum dikonfigurasi.');
        }

        $productionMode = (bool) config('subscription_billing.midtrans.is_production');
        $livePaymentsEnabled = (bool) config('subscription_billing.midtrans.live_payments_enabled');
        if (($productionMode && (! $livePaymentsEnabled || app()->environment() !== 'production'))
            || (app()->environment() === 'production' && (! $productionMode || ! $livePaymentsEnabled))) {
            abort(503, 'Midtrans production billing belum diotorisasi.');
        }
    }
}

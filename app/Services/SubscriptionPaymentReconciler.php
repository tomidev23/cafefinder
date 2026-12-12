<?php

namespace App\Services;

use App\Contracts\SubscriptionPaymentGateway;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Illuminate\Support\Facades\DB;

class SubscriptionPaymentReconciler
{
    public function __construct(
        private readonly SubscriptionPaymentGateway $gateway,
        private readonly SubscriptionPaymentApplication $application,
    ) {}

    /** @return array{checked: int, applied: int, deferred: int, review: int} */
    public function run(?int $limit = null): array
    {
        if (! config('subscription_billing.enabled')) {
            return ['checked' => 0, 'applied' => 0, 'deferred' => 0, 'review' => 0];
        }

        $limit = min(250, max(1, $limit ?? (int) config('subscription_billing.reconciliation_batch_size', 50)));
        $payments = SubscriptionPayment::query()
            ->with('invoice:id,cafe_id,subscription_id')
            ->where(fn ($query) => $query
                ->whereIn('status', [
                    SubscriptionPaymentStatus::CREATING->value,
                    SubscriptionPaymentStatus::PENDING->value,
                    SubscriptionPaymentStatus::RECONCILIATION_REQUIRED->value,
                ])
                ->orWhere(fn ($scheduled) => $scheduled
                    ->where('status', SubscriptionPaymentStatus::SUCCESSFUL->value)
                    ->where('application_status', SubscriptionPaymentApplicationStatus::PENDING->value)
                    ->whereHas('invoice', fn ($invoice) => $invoice
                        ->whereNotNull('period_starts_at')
                        ->where('period_starts_at', '<=', now())))
                ->orWhere(fn ($terminal) => $terminal
                    ->whereIn('status', [
                        SubscriptionPaymentStatus::FAILED->value,
                        SubscriptionPaymentStatus::EXPIRED->value,
                        SubscriptionPaymentStatus::CANCELED->value,
                    ])
                    ->where('updated_at', '<=', now()->subMinutes(5))))
            ->where('application_status', '!=', SubscriptionPaymentApplicationStatus::APPLIED->value)
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $result = ['checked' => 0, 'applied' => 0, 'deferred' => 0, 'review' => 0];
        foreach ($payments as $payment) {
            $result['checked']++;
            $status = $this->gateway->transactionStatus($payment->provider_order_id);
            if (! $status->available) {
                $payment->forceFill(['updated_at' => now()->utc()])->saveQuietly();
                $result['deferred']++;

                continue;
            }
            if (! $status->found) {
                $payment->forceFill(['updated_at' => now()->utc()])->saveQuietly();
                $result['deferred']++;

                continue;
            }

            if (($status->data['order_id'] ?? null) !== $payment->provider_order_id) {
                $this->markReview($payment, 'provider_order_mismatch');
                $result['review']++;

                continue;
            }

            $providerStatus = (string) ($status->data['transaction_status'] ?? '');
            if ($providerStatus === 'settlement') {
                $applied = $this->application->apply($payment->id, $status->data);
                $applied ? $result['applied']++ : $result['review']++;

                continue;
            }

            $mapped = match ($providerStatus) {
                'pending' => SubscriptionPaymentStatus::PENDING,
                'deny', 'failure' => SubscriptionPaymentStatus::FAILED,
                'expire' => SubscriptionPaymentStatus::EXPIRED,
                'cancel' => SubscriptionPaymentStatus::CANCELED,
                default => SubscriptionPaymentStatus::RECONCILIATION_REQUIRED,
            };

            DB::transaction(function () use ($payment, $mapped, $providerStatus): void {
                $context = $this->lockPaymentContext($payment);
                if ($context === null) {
                    return;
                }
                [, $subscription, $invoice, $lockedPayment] = $context;

                if ($lockedPayment->status === SubscriptionPaymentStatus::SUCCESSFUL) {
                    return;
                }

                if (in_array($lockedPayment->status, [
                    SubscriptionPaymentStatus::FAILED,
                    SubscriptionPaymentStatus::EXPIRED,
                    SubscriptionPaymentStatus::CANCELED,
                ], true) && $mapped !== SubscriptionPaymentStatus::RECONCILIATION_REQUIRED) {
                    $lockedPayment->forceFill(['updated_at' => now()->utc()])->saveQuietly();

                    return;
                }

                if ($mapped === SubscriptionPaymentStatus::RECONCILIATION_REQUIRED) {
                    $shouldAudit = $lockedPayment->status !== SubscriptionPaymentStatus::RECONCILIATION_REQUIRED
                        || $lockedPayment->application_status !== SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED
                        || $invoice->status !== SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED;
                    $lockedPayment->forceFill([
                        'status' => $mapped,
                        'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED,
                        'failure_code' => 'provider_status_requires_review',
                        'updated_at' => now()->utc(),
                    ])->save();
                    $this->markInvoiceForReview($lockedPayment, $invoice, 'provider_status_requires_review', $shouldAudit);

                    return;
                }

                $lockedPayment->forceFill([
                    'status' => $mapped,
                    'failure_code' => in_array($providerStatus, ['deny', 'failure'], true) ? 'provider_payment_failed' : null,
                    'updated_at' => now()->utc(),
                ])->save();
                $this->expireInvoiceIfNoLiveAttempt($invoice, $subscription);
            }, attempts: 3);
        }

        $this->expireUnattemptedInvoices();

        return $result;
    }

    private function expireInvoiceIfNoLiveAttempt(SubscriptionInvoice $invoice, Subscription $subscription): void
    {
        if ($invoice === null || $invoice->status !== SubscriptionInvoiceStatus::ISSUED
            || $invoice->expires_at->isFuture()) {
            return;
        }

        $hasLiveAttempt = SubscriptionPayment::query()
            ->where('subscription_invoice_id', $invoice->id)
            ->whereIn('status', [
                SubscriptionPaymentStatus::CREATING->value,
                SubscriptionPaymentStatus::PENDING->value,
                SubscriptionPaymentStatus::RECONCILIATION_REQUIRED->value,
            ])->exists();
        if (! $hasLiveAttempt) {
            $invoice->forceFill(['status' => SubscriptionInvoiceStatus::EXPIRED])->save();
            $this->cancelPendingSubscriptionWithoutOpenInvoice($subscription);
        }
    }

    private function expireUnattemptedInvoices(): void
    {
        $invoices = SubscriptionInvoice::query()
            ->where('status', SubscriptionInvoiceStatus::ISSUED->value)
            ->where('expires_at', '<=', now())
            ->whereDoesntHave('payments', fn ($query) => $query->whereIn('status', [
                SubscriptionPaymentStatus::CREATING->value,
                SubscriptionPaymentStatus::PENDING->value,
                SubscriptionPaymentStatus::RECONCILIATION_REQUIRED->value,
            ]))
            ->orderBy('id')
            ->limit(250)
            ->get();

        foreach ($invoices as $invoicePointer) {
            DB::transaction(function () use ($invoicePointer): void {
                $cafe = Cafe::query()->lockForUpdate()->find($invoicePointer->cafe_id);
                $subscription = Subscription::query()->lockForUpdate()->find($invoicePointer->subscription_id);
                $invoice = SubscriptionInvoice::query()->lockForUpdate()->find($invoicePointer->id);
                if ($cafe !== null && $subscription !== null
                    && $invoice?->status === SubscriptionInvoiceStatus::ISSUED
                    && $invoice->expires_at->lessThanOrEqualTo(now())) {
                    $invoice->forceFill(['status' => SubscriptionInvoiceStatus::EXPIRED])->save();
                    $this->cancelPendingSubscriptionWithoutOpenInvoice($subscription);
                }
            }, attempts: 3);
        }
    }

    private function cancelPendingSubscriptionWithoutOpenInvoice(Subscription $subscription): void
    {
        if ($subscription->status !== SubscriptionStatus::PENDING_PAYMENT) {
            return;
        }

        $hasIssuedInvoice = SubscriptionInvoice::query()
            ->where('subscription_id', $subscription->id)
            ->where('status', SubscriptionInvoiceStatus::ISSUED->value)
            ->where('expires_at', '>', now())
            ->exists();
        if ($hasIssuedInvoice) {
            return;
        }

        $subscription->forceFill([
            'status' => SubscriptionStatus::CANCELED,
            'canceled_at' => now()->utc(),
            'ended_at' => now()->utc(),
        ])->save();
        PlatformAuditLog::query()->create([
            'actor_id' => null,
            'action' => 'subscription.pending_purchase_expired',
            'target_type' => Subscription::class,
            'target_id' => (string) $subscription->id,
            'metadata' => ['status_before' => SubscriptionStatus::PENDING_PAYMENT->value, 'status_after' => SubscriptionStatus::CANCELED->value],
        ]);
    }

    private function markReview(SubscriptionPayment $payment, string $reason): void
    {
        DB::transaction(function () use ($payment, $reason): void {
            $context = $this->lockPaymentContext($payment);
            if ($context === null) {
                return;
            }
            [, , $invoice, $locked] = $context;
            if ($locked->status === SubscriptionPaymentStatus::SUCCESSFUL) {
                return;
            }

            $shouldAudit = $locked->status !== SubscriptionPaymentStatus::RECONCILIATION_REQUIRED
                || $locked->application_status !== SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED
                || $invoice->status !== SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED;
            $locked->forceFill([
                'status' => SubscriptionPaymentStatus::RECONCILIATION_REQUIRED,
                'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED,
                'failure_code' => $reason,
                'updated_at' => now()->utc(),
            ])->save();
            $this->markInvoiceForReview($locked, $invoice, $reason, $shouldAudit);
        }, attempts: 3);
    }

    private function markInvoiceForReview(
        SubscriptionPayment $payment,
        SubscriptionInvoice $invoice,
        string $reason,
        bool $shouldAudit = true,
    ): void {
        if ($invoice !== null && $invoice->status === SubscriptionInvoiceStatus::ISSUED) {
            $invoice->forceFill(['status' => SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED])->save();
        }

        if (! $shouldAudit) {
            return;
        }

        PlatformAuditLog::query()->create([
            'actor_id' => null,
            'action' => 'subscription.payment.reconciliation_required',
            'target_type' => SubscriptionPayment::class,
            'target_id' => (string) $payment->id,
            'metadata' => ['invoice_id' => $payment->subscription_invoice_id, 'reason_code' => $reason],
        ]);
    }

    /** @return array{Cafe, Subscription, SubscriptionInvoice, SubscriptionPayment}|null */
    private function lockPaymentContext(SubscriptionPayment $payment): ?array
    {
        $invoicePointer = $payment->invoice;
        if (! $invoicePointer instanceof SubscriptionInvoice) {
            return null;
        }

        $cafe = Cafe::query()->lockForUpdate()->find($invoicePointer->cafe_id);
        $subscription = Subscription::query()->lockForUpdate()->find($invoicePointer->subscription_id);
        $invoice = SubscriptionInvoice::query()->lockForUpdate()->find($invoicePointer->id);
        $lockedPayment = SubscriptionPayment::query()->lockForUpdate()->find($payment->id);

        if (! $cafe instanceof Cafe || ! $subscription instanceof Subscription
            || ! $invoice instanceof SubscriptionInvoice || ! $lockedPayment instanceof SubscriptionPayment) {
            return null;
        }

        return [$cafe, $subscription, $invoice, $lockedPayment];
    }
}

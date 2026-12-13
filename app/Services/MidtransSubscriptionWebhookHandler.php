<?php

namespace App\Services;

use App\Contracts\SubscriptionPaymentGateway;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Models\Cafe;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionWebhookEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class MidtransSubscriptionWebhookHandler
{
    public function __construct(
        private readonly SubscriptionPaymentGateway $gateway,
        private readonly SubscriptionPaymentApplication $application,
    ) {}

    /** @param array<string, mixed> $notification */
    public function handle(array $notification): int
    {
        try {
            $verified = $this->gateway->verifyNotification($notification);
        } catch (Throwable) {
            return 503;
        }

        $fingerprint = $this->fingerprint($notification);
        DB::table('subscription_webhook_events')->insertOrIgnore([
            'provider' => 'midtrans',
            'event_fingerprint' => $fingerprint,
            'verification_status' => $verified ? 'verified' : 'rejected',
            'processing_status' => $verified ? 'received' : 'processed',
            'received_at' => now()->utc(),
            'processed_at' => $verified ? null : now()->utc(),
            'failure_code' => $verified ? null : 'invalid_signature',
            'created_at' => now()->utc(),
            'updated_at' => now()->utc(),
        ]);

        $event = SubscriptionWebhookEvent::query()
            ->where('provider', 'midtrans')
            ->where('event_fingerprint', $fingerprint)
            ->firstOrFail();

        if (! $verified) {
            return 403;
        }

        if ($event->processing_status === 'processed') {
            return 200;
        }

        $orderId = $notification['order_id'] ?? null;
        if (! is_string($orderId) || $orderId === '') {
            $this->finishEvent($event->id, null, 'malformed_notification');

            return 200;
        }

        $payment = SubscriptionPayment::query()
            ->with('invoice:id,cafe_id,subscription_id')
            ->where('provider_order_id', $orderId)
            ->first();
        if (! $payment instanceof SubscriptionPayment) {
            $this->finishEvent($event->id, null, 'unknown_order_reference');

            return 200;
        }

        $shouldQuery = DB::transaction(function () use ($event, $payment): bool {
            $lockedEvent = SubscriptionWebhookEvent::query()->lockForUpdate()->find($event->id);
            if ($lockedEvent === null || $lockedEvent->processing_status === 'processed') {
                return false;
            }
            if ($lockedEvent->processing_status === 'processing') {
                return false;
            }

            $lockedEvent->forceFill([
                'subscription_payment_id' => $payment->id,
                'processing_status' => 'processing',
                'failure_code' => null,
            ])->save();

            return true;
        }, attempts: 3);

        if (! $shouldQuery) {
            return 200;
        }

        $status = $this->gateway->transactionStatus($payment->provider_order_id);
        if (! $status->available || ! $status->found) {
            $this->failEvent($event->id, $status->failureCode ?? 'status_unavailable');

            return 503;
        }

        $providerOrderId = $status->data['order_id'] ?? null;
        $transactionStatus = $status->data['transaction_status'] ?? null;
        if (! is_string($providerOrderId) || $providerOrderId !== $payment->provider_order_id) {
            $this->markReconciliation($payment, $event, 'provider_order_mismatch');

            return 200;
        }

        if ($transactionStatus === 'settlement') {
            try {
                $this->application->apply($payment->id, $status->data);
            } catch (QueryException $exception) {
                $this->recordSettlementFailure($event->id, $payment->id, $exception);

                return 503;
            } catch (Throwable $exception) {
                $this->recordSettlementFailure($event->id, $payment->id, $exception);

                return 503;
            }
            $this->finishEvent($event->id, $payment->id, null);

            return 200;
        }

        $mappedStatus = $this->mapStatus(is_string($transactionStatus) ? $transactionStatus : '');
        DB::transaction(function () use ($payment, $event, $mappedStatus): void {
            $context = $this->lockPaymentContext($payment);
            if ($context === null) {
                $this->finishEvent($event->id, $payment->id, 'payment_context_unavailable');

                return;
            }
            [, , $lockedInvoice, $lockedPayment] = $context;

            if (in_array($lockedPayment->status, [
                SubscriptionPaymentStatus::FAILED,
                SubscriptionPaymentStatus::EXPIRED,
                SubscriptionPaymentStatus::CANCELED,
            ], true) && $mappedStatus !== SubscriptionPaymentStatus::RECONCILIATION_REQUIRED) {
                $lockedPayment->forceFill(['updated_at' => now()->utc()])->saveQuietly();
                $this->finishEvent($event->id, $payment->id, null);

                return;
            }

            if ($lockedPayment !== null && $lockedPayment->status !== SubscriptionPaymentStatus::SUCCESSFUL) {
                if ($mappedStatus === SubscriptionPaymentStatus::RECONCILIATION_REQUIRED) {
                    $shouldAudit = $lockedPayment->status !== SubscriptionPaymentStatus::RECONCILIATION_REQUIRED
                        || $lockedPayment->application_status !== SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED
                        || $lockedInvoice->status !== SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED;
                    $lockedPayment->forceFill([
                        'status' => SubscriptionPaymentStatus::RECONCILIATION_REQUIRED,
                        'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED,
                        'failure_code' => 'provider_status_requires_review',
                        'updated_at' => now()->utc(),
                    ])->save();
                    if ($lockedInvoice?->status === SubscriptionInvoiceStatus::ISSUED) {
                        $lockedInvoice->forceFill(['status' => SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED])->save();
                    }
                    if ($shouldAudit) {
                        $this->auditReconciliation($lockedPayment, 'provider_status_requires_review');
                    }
                } else {
                    $lockedPayment->forceFill([
                        'status' => $mappedStatus,
                        'failure_code' => $mappedStatus === SubscriptionPaymentStatus::FAILED ? 'provider_payment_failed' : null,
                        'updated_at' => now()->utc(),
                    ])->save();
                }
            } elseif ($lockedPayment->status === SubscriptionPaymentStatus::SUCCESSFUL) {
                $lockedPayment->forceFill(['updated_at' => now()->utc()])->saveQuietly();
            }

            $lockedEvent = SubscriptionWebhookEvent::query()->lockForUpdate()->find($event->id);
            $lockedEvent?->forceFill([
                'subscription_payment_id' => $payment->id,
                'processing_status' => 'processed',
                'processed_at' => now()->utc(),
                'failure_code' => $mappedStatus === SubscriptionPaymentStatus::RECONCILIATION_REQUIRED
                    ? 'provider_status_requires_review'
                    : null,
            ])->save();
        }, attempts: 3);

        return 200;
    }

    private function mapStatus(string $status): SubscriptionPaymentStatus
    {
        return match ($status) {
            'pending' => SubscriptionPaymentStatus::PENDING,
            'deny', 'failure' => SubscriptionPaymentStatus::FAILED,
            'expire' => SubscriptionPaymentStatus::EXPIRED,
            'cancel' => SubscriptionPaymentStatus::CANCELED,
            default => SubscriptionPaymentStatus::RECONCILIATION_REQUIRED,
        };
    }

    /** @param array<string, mixed> $notification */
    private function fingerprint(array $notification): string
    {
        $fields = [
            'order_id', 'transaction_id', 'transaction_status', 'status_code', 'gross_amount',
            'currency', 'payment_type', 'fraud_status', 'settlement_time', 'transaction_time', 'signature_key',
        ];
        $safe = [];
        foreach ($fields as $field) {
            $value = $notification[$field] ?? null;
            if (is_string($value) || is_int($value) || is_bool($value) || $value === null) {
                $safe[$field] = $value;
            }
        }

        ksort($safe);

        return hash('sha256', json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function finishEvent(int $eventId, ?int $paymentId, ?string $failureCode): void
    {
        DB::table('subscription_webhook_events')->where('id', $eventId)->update([
            'subscription_payment_id' => $paymentId,
            'processing_status' => 'processed',
            'processed_at' => now()->utc(),
            'failure_code' => $failureCode,
            'updated_at' => now()->utc(),
        ]);
    }

    private function failEvent(int $eventId, string $failureCode): void
    {
        DB::table('subscription_webhook_events')->where('id', $eventId)->update([
            'processing_status' => 'failed',
            'failure_code' => $failureCode,
            'updated_at' => now()->utc(),
        ]);
    }

    private function recordSettlementFailure(int $eventId, int $paymentId, Throwable $exception): void
    {
        $context = [
            'webhook_event_id' => $eventId,
            'payment_id' => $paymentId,
            'exception_class' => $exception::class,
            'failure_code' => 'settlement_processing_failed',
        ];

        if ($exception instanceof QueryException) {
            $sqlState = $exception->errorInfo[0] ?? null;
            $driverCode = $exception->errorInfo[1] ?? null;

            if (is_string($sqlState) && preg_match('/\A[A-Z0-9]{5}\z/i', $sqlState) === 1) {
                $context['sql_state'] = strtoupper($sqlState);
            }

            if (is_int($driverCode) || (is_string($driverCode) && ctype_digit($driverCode))) {
                $context['driver_code'] = (int) $driverCode;
            }
        }

        Log::error('Verified subscription settlement could not be applied; reconciliation is required.', $context);

        try {
            $this->failEvent($eventId, 'settlement_processing_failed');
        } catch (Throwable $persistenceException) {
            Log::critical('Subscription webhook failure state could not be persisted.', [
                'webhook_event_id' => $eventId,
                'payment_id' => $paymentId,
                'exception_class' => $persistenceException::class,
                'failure_code' => 'webhook_failure_state_persistence_failed',
            ]);
        }
    }

    private function markReconciliation(SubscriptionPayment $payment, SubscriptionWebhookEvent $event, string $reason): void
    {
        DB::transaction(function () use ($payment, $event, $reason): void {
            $context = $this->lockPaymentContext($payment);
            if ($context === null) {
                $this->finishEvent($event->id, $payment->id, $reason);

                return;
            }
            [, , $invoice, $lockedPayment] = $context;
            if ($lockedPayment->status !== SubscriptionPaymentStatus::SUCCESSFUL) {
                $shouldAudit = $lockedPayment->status !== SubscriptionPaymentStatus::RECONCILIATION_REQUIRED
                    || $lockedPayment->application_status !== SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED
                    || $invoice->status !== SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED;
                $lockedPayment->forceFill([
                    'status' => SubscriptionPaymentStatus::RECONCILIATION_REQUIRED,
                    'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED,
                    'failure_code' => $reason,
                    'updated_at' => now()->utc(),
                ])->save();
                if ($invoice->status === SubscriptionInvoiceStatus::ISSUED) {
                    $invoice->forceFill(['status' => SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED])->save();
                }
                if ($shouldAudit) {
                    $this->auditReconciliation($lockedPayment, $reason);
                }
            }
            $this->finishEvent($event->id, $payment->id, $reason);
        }, attempts: 3);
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

    private function auditReconciliation(SubscriptionPayment $payment, string $reason): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => null,
            'action' => 'subscription.payment.reconciliation_required',
            'target_type' => SubscriptionPayment::class,
            'target_id' => (string) $payment->id,
            'metadata' => ['invoice_id' => $payment->subscription_invoice_id, 'reason_code' => $reason],
        ]);
    }
}

<?php

namespace App\Services\Admin\Monetization;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentMethod;
use App\Enums\SubscriptionPaymentStatus;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Services\SubscriptionLifecycle;
use Carbon\CarbonImmutable;

class MonitoringPresenter
{
    /** @return array<string, mixed> */
    public function subscriptionRow(Subscription $subscription, SubscriptionLifecycle $lifecycle, CarbonImmutable $now): array
    {
        $price = $subscription->price;
        $plan = $price?->plan;
        $owner = $subscription->cafe?->owner;

        return [
            'id' => (int) $subscription->id,
            'cafe' => ['id' => (int) $subscription->cafe_id, 'name' => $subscription->cafe?->name],
            'owner' => $owner === null ? null : [
                'name' => $owner->name,
                'active' => $owner->deactivated_at === null,
                'verified' => $owner->email_verified_at !== null,
            ],
            'status' => $lifecycle->effectiveStatus($subscription, $now)->value,
            'storedStatus' => $subscription->status->value,
            'plan' => $plan === null ? null : ['slug' => $plan->slug, 'name' => $plan->name],
            'priceSnapshot' => $price === null ? null : [
                'version' => (int) $price->version,
                'interval' => $price->billing_interval->value,
                'currency' => $price->currency,
                'amount' => (string) $price->amount,
            ],
            'currentPeriodStartsAt' => $this->jakarta($subscription->current_period_starts_at),
            'currentPeriodEndsAt' => $this->jakarta($subscription->current_period_ends_at),
            'trialStartsAt' => $this->jakarta($subscription->trial_starts_at),
            'trialEndsAt' => $this->jakarta($subscription->trial_ends_at),
            'gracePeriodEndsAt' => $this->jakarta($subscription->grace_period_ends_at),
            'cancelAtPeriodEnd' => (bool) $subscription->cancel_at_period_end,
            'cancellationScheduledAt' => $this->jakarta($subscription->cancellation_scheduled_at),
            'scheduledChange' => $subscription->scheduledPrice === null ? null : [
                'plan' => $subscription->scheduledPrice->plan?->name,
                'interval' => $subscription->scheduledPrice->billing_interval->value,
                'amount' => (string) $subscription->scheduledPrice->amount,
                'effectiveAt' => $this->jakarta($subscription->scheduled_plan_change_at),
                'key' => $subscription->scheduled_plan_change_key,
            ],
            'billingAnchorDay' => $subscription->billing_anchor_day,
            'createdAt' => $this->jakarta($subscription->created_at),
        ];
    }

    /** @return array<string, mixed> */
    public function invoiceRow(object $invoice, ?string $cafeName = null, ?object $paymentSummary = null): array
    {
        $status = $invoice->status instanceof SubscriptionInvoiceStatus ? $invoice->status->value : (string) $invoice->status;
        $interval = $invoice->billing_interval instanceof BillingInterval ? $invoice->billing_interval->value : (string) $invoice->billing_interval;

        return [
            'id' => (int) $invoice->id,
            'number' => (string) $invoice->invoice_number,
            'cafe' => $cafeName ?? ($invoice->cafe_name ?? null),
            'plan' => ['slug' => (string) $invoice->plan_slug_snapshot, 'name' => (string) $invoice->plan_name_snapshot, 'version' => (int) $invoice->price_version_snapshot],
            'interval' => $interval,
            'currency' => (string) $invoice->currency,
            'subtotal' => (string) $invoice->subtotal_amount,
            'taxRateBasisPoints' => (int) $invoice->tax_rate_basis_points,
            'taxAmount' => (string) $invoice->tax_amount,
            'total' => (string) $invoice->total_amount,
            'status' => $status,
            'periodStartsAt' => $this->jakarta($invoice->period_starts_at),
            'periodEndsAt' => $this->jakarta($invoice->period_ends_at),
            'issuedAt' => $this->jakarta($invoice->issued_at),
            'dueAt' => $this->jakarta($invoice->due_at),
            'expiresAt' => $this->jakarta($invoice->expires_at),
            'paidAt' => $this->jakarta($invoice->paid_at),
            'applicationStatus' => $invoice->application_status ?? $this->summarizeInvoiceApplication($invoice, $paymentSummary),
            'applicationCounts' => isset($invoice->applied_count) || $paymentSummary !== null ? [
                'applied' => (int) ($invoice->applied_count ?? $paymentSummary->applied_count ?? 0),
                'pending' => (int) ($invoice->pending_count ?? $paymentSummary->pending_count ?? 0),
                'reconciliationRequired' => (int) ($invoice->reconciliation_count ?? $paymentSummary->reconciliation_count ?? 0),
            ] : null,
            'detailUrl' => route('admin.monetization.invoices.show', (int) $invoice->id),
        ];
    }

    /** @return array<string, mixed> */
    public function paymentRow(object $payment, ?string $cafeName = null): array
    {
        $status = $payment->status instanceof SubscriptionPaymentStatus ? $payment->status->value : (string) $payment->status;
        $applicationStatus = $payment->application_status instanceof SubscriptionPaymentApplicationStatus
            ? $payment->application_status->value
            : (string) $payment->application_status;
        $method = $payment->payment_method instanceof SubscriptionPaymentMethod ? $payment->payment_method->value : (string) $payment->payment_method;

        return [
            'id' => (int) $payment->id,
            'reference' => (string) $payment->reference,
            'invoiceNumber' => (string) ($payment->invoice_number ?? $payment->invoice?->invoice_number ?? ''),
            'invoiceUrl' => isset($payment->subscription_invoice_id) ? route('admin.monetization.invoices.show', (int) $payment->subscription_invoice_id) : null,
            'cafe' => $cafeName ?? ($payment->cafe_name ?? $payment->invoice?->cafe?->name ?? null),
            'plan' => $payment->plan_name_snapshot ?? null,
            'interval' => $payment->billing_interval instanceof BillingInterval ? $payment->billing_interval->value : ($payment->billing_interval ?? null),
            'currency' => (string) $payment->currency,
            'amount' => (string) $payment->amount,
            'verifiedAmount' => $payment->provider_amount === null ? null : (string) $payment->provider_amount,
            'verifiedCurrency' => $payment->provider_currency,
            'status' => $status,
            'applicationStatus' => $applicationStatus,
            'verified' => $payment->verified_at !== null && $payment->provider_transaction_id !== null,
            'reconciliationRequired' => $status === SubscriptionPaymentStatus::RECONCILIATION_REQUIRED->value
                || $applicationStatus === SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED->value,
            'method' => $method,
            'createdAt' => $this->jakarta($payment->created_at),
            'verifiedAt' => $this->jakarta($payment->verified_at),
            'expiresAt' => $this->jakarta($payment->expires_at ?? null),
            'appliedAt' => $this->jakarta($payment->subscription_applied_at),
            'failureReason' => $this->safeReason($payment->failure_code ?? null),
            'detailUrl' => route('admin.monetization.payments.show', (int) $payment->id),
        ];
    }

    private function jakarta(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->setTimezone('Asia/Jakarta')->toIso8601String();
    }

    private function safeReason(?string $code): string
    {
        return match ($code) {
            'provider_data_mismatch', 'settlement_amount_or_method_mismatch' => 'Data settlement tidak cocok dan perlu ditinjau',
            'settlement_requires_review', 'settlement_processing_failed' => 'Settlement menunggu peninjauan',
            'schedule_identity_mismatch', 'old_schedule_invoice' => 'Jadwal invoice berbeda dari jadwal aktif',
            'subscription_conflict' => 'Status subscription memerlukan rekonsiliasi',
            'provider_transaction_reference_conflict' => 'Referensi transaksi provider bentrok',
            'invoice_schedule_identity_missing' => 'Identitas jadwal invoice tidak tersedia',
            'provider_order_mismatch' => 'Referensi order provider tidak cocok',
            'provider_status_requires_review', 'status_unavailable' => 'Status provider belum dapat dipastikan',
            'unknown_order_reference' => 'Referensi pembayaran tidak dikenal',
            'malformed_notification' => 'Notifikasi provider tidak valid',
            'payment_context_unavailable' => 'Konteks pembayaran belum tersedia',
            default => $code === null ? 'Tidak ada keterangan' : 'Perlu peninjauan operator',
        };
    }

    /** @return list<array<string, mixed>> */
    public function subscriptionAuditHistory(int $subscriptionId): array
    {
        return $this->auditHistory(Subscription::class, $subscriptionId);
    }

    /** @return list<array<string, mixed>> */
    public function targetAuditHistory(string $targetType, int $targetId): array
    {
        return $this->auditHistory($targetType, $targetId);
    }

    /** @return list<array<string, mixed>> */
    private function auditHistory(string $targetType, int $targetId): array
    {
        return PlatformAuditLog::query()->where('target_type', $targetType)->where('target_id', $targetId)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get(['actor_id', 'action', 'target_type', 'target_id', 'metadata', 'created_at'])
            ->map(function (PlatformAuditLog $log): array {
                $source = is_array($log->metadata) ? $log->metadata : [];
                $metadata = array_intersect_key($source, array_flip([
                    'reason_code', 'status_before', 'status_after', 'plan_before', 'plan_after', 'effective_at',
                    'target_slot_limit', 'promotion_ids', 'schedule_key', 'period_starts_at', 'period_ends_at',
                ]));
                foreach (['before', 'after'] as $state) {
                    if (isset($source[$state]) && is_array($source[$state])) {
                        $metadata[$state] = array_intersect_key($source[$state], array_flip([
                            'status', 'cancel_at_period_end', 'cancellation_scheduled_at', 'grace_period_ends_at',
                            'scheduled_subscription_plan_price_id', 'scheduled_plan_change_at',
                            'scheduled_plan_change_key', 'trial_ends_at', 'current_period_ends_at',
                        ]));
                    }
                }

                return [
                    'actorId' => $log->actor_id === null ? null : (int) $log->actor_id,
                    'action' => (string) $log->action,
                    'metadata' => $metadata,
                    'createdAt' => $this->jakarta($log->created_at),
                ];
            })->all();
    }

    private function summarizeInvoiceApplication(object $invoice, ?object $summary): string
    {
        if ($summary === null) {
            return 'not_applied';
        }
        if ((int) $summary->reconciliation_count > 0) {
            return 'reconciliation_required';
        }
        if ((int) $summary->pending_count > 0) {
            return isset($invoice->period_starts_at)
                && CarbonImmutable::parse($invoice->period_starts_at, 'UTC')->greaterThan(now()->utc())
                ? 'scheduled_application'
                : 'pending_application';
        }

        return (int) $summary->applied_count > 0 ? 'applied' : 'not_applied';
    }

    /** @return array<string, mixed> */
    public function webhookEvent(object $event): array
    {
        return [
            'id' => (int) $event->id,
            'paymentId' => $event->subscription_payment_id === null ? null : (int) $event->subscription_payment_id,
            ...$this->webhookEventDetails($event),
        ];
    }

    /** @return array<string, string|null> */
    public function webhookEventDetails(object $event): array
    {
        return [
            'verificationStatus' => (string) $event->verification_status,
            'processingStatus' => (string) $event->processing_status,
            'receivedAt' => $this->jakarta($event->received_at),
            'processedAt' => $this->jakarta($event->processed_at),
            'reason' => $this->safeReason($event->failure_code),
        ];
    }
}

<?php

namespace App\Services;

use App\Enums\SubscriptionInvoicePurpose;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlanPrice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubscriptionPaymentApplication
{
    public function __construct(
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly CafePromotionService $promotions,
        private readonly SubscriptionDowngradePromotionSelectionService $promotionSelections,
    ) {}

    /** Apply an administrator-verified bank transaction through the established payment lifecycle. */
    public function applyManuallyVerified(int $paymentId, string $transactionReference, CarbonImmutable $paidAt): bool
    {
        $payment = SubscriptionPayment::query()->find($paymentId);
        if (! $payment instanceof SubscriptionPayment
            || $payment->provider !== 'manual_bank_transfer'
            || $payment->payment_method !== 'manual_bank_transfer'
            || $payment->status !== SubscriptionPaymentStatus::PENDING
            || trim($transactionReference) === '') {
            return false;
        }

        return $this->apply($paymentId, [
            'order_id' => $payment->provider_order_id,
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'currency' => $payment->currency,
            'payment_type' => 'manual_bank_transfer',
            'transaction_id' => trim($transactionReference),
            'settlement_time' => $paidAt->utc()->toISOString(),
            'gross_amount' => number_format($payment->amount, 2, '.', ''),
        ]);
    }

    /** Apply a previously verified manual transaction when its invoiced future period begins. */
    public function applyPreviouslyVerifiedManualPayment(int $paymentId): bool
    {
        $payment = SubscriptionPayment::query()->find($paymentId);
        if (! $payment instanceof SubscriptionPayment
            || $payment->provider !== 'manual_bank_transfer'
            || $payment->payment_method !== 'manual_bank_transfer'
            || $payment->status !== SubscriptionPaymentStatus::SUCCESSFUL
            || $payment->application_status !== SubscriptionPaymentApplicationStatus::PENDING
            || $payment->provider_transaction_id === null
            || $payment->verified_at === null
            || $payment->provider_amount !== $payment->amount
            || $payment->provider_currency !== 'IDR') {
            return false;
        }

        return $this->apply($paymentId, [
            'order_id' => $payment->provider_order_id,
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'currency' => 'IDR',
            'payment_type' => 'manual_bank_transfer',
            'transaction_id' => $payment->provider_transaction_id,
            'settlement_time' => $payment->verified_at->utc()->toISOString(),
            'gross_amount' => number_format($payment->amount, 2, '.', ''),
        ]);
    }

    /** @param array<string, mixed> $providerStatus */
    public function apply(int $paymentId, array $providerStatus): bool
    {
        $pointers = SubscriptionPayment::query()
            ->with('invoice:id,cafe_id,subscription_id')
            ->find($paymentId);
        if (! $pointers instanceof SubscriptionPayment || ! $pointers->invoice instanceof SubscriptionInvoice) {
            return false;
        }

        return DB::transaction(function () use ($paymentId, $pointers, $providerStatus): bool {
            $invoicePointer = $pointers->invoice;
            $cafe = Cafe::query()->lockForUpdate()->find($invoicePointer->cafe_id);
            $subscription = Subscription::query()->lockForUpdate()->find($invoicePointer->subscription_id);
            $invoice = SubscriptionInvoice::query()->lockForUpdate()->find($invoicePointer->id);
            $payment = SubscriptionPayment::query()->lockForUpdate()->find($paymentId);

            if (! $cafe instanceof Cafe || ! $subscription instanceof Subscription
                || ! $invoice instanceof SubscriptionInvoice || ! $payment instanceof SubscriptionPayment) {
                return false;
            }

            $evidence = $this->settlementEvidence($payment, $providerStatus);
            if ($evidence === null) {
                $this->requireReconciliation($invoice, $payment, 'provider_data_mismatch');

                return false;
            }

            $paidAt = $evidence['paidAt'];
            $transactionId = $evidence['transactionId'];
            $scheduleKey = $subscription->scheduled_plan_change_key;
            $scheduledTargetMatches = $scheduleKey !== null
                && (int) $subscription->scheduled_subscription_plan_price_id === (int) $invoice->subscription_plan_price_id
                && $subscription->scheduled_plan_change_at !== null
                && $invoice->period_starts_at?->equalTo($subscription->scheduled_plan_change_at) === true;
            $invoiceScheduleKey = $this->scheduleKeyFromCycle($invoice->cycle_key);
            $alreadyApplied = $payment->fresh()->application_status === SubscriptionPaymentApplicationStatus::APPLIED;
            if ($alreadyApplied) {
                return true;
            }

            $alreadyVerifiedForFuturePeriod = $invoice->status === SubscriptionInvoiceStatus::PAID
                && $payment->status === SubscriptionPaymentStatus::SUCCESSFUL
                && $payment->application_status === SubscriptionPaymentApplicationStatus::PENDING
                && $payment->provider_transaction_id === $transactionId
                && $payment->verified_at?->equalTo($paidAt) === true
                && $invoice->paid_at?->equalTo($paidAt) === true;

            $otherSuccessfulPayment = SubscriptionPayment::query()
                ->where('subscription_invoice_id', $invoice->id)
                ->where('status', SubscriptionPaymentStatus::SUCCESSFUL->value)
                ->where('id', '<>', $payment->id)
                ->exists();

            if ($otherSuccessfulPayment || ($invoice->status === SubscriptionInvoiceStatus::PAID && ! $alreadyVerifiedForFuturePeriod)
                || $invoice->status === SubscriptionInvoiceStatus::VOIDED
                || $paidAt->greaterThan($invoice->expires_at)) {
                $payment->forceFill([
                    'status' => SubscriptionPaymentStatus::SUCCESSFUL,
                    'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED,
                    'verified_at' => $paidAt,
                    'provider_transaction_id' => $transactionId,
                    'failure_code' => 'settlement_requires_review',
                ])->save();
                $this->requireReconciliation($invoice, $payment, 'settlement_requires_review');
                $this->audit($payment, 'subscription.payment.settlement_requires_review', [
                    'invoice_id' => $invoice->id,
                    'amount_rupiah' => $payment->amount,
                    'currency' => 'IDR',
                ]);

                return false;
            }

            if (SubscriptionPayment::query()->where('provider_transaction_id', $transactionId)
                ->where('id', '<>', $payment->id)->exists()) {
                $payment->forceFill([
                    'status' => SubscriptionPaymentStatus::SUCCESSFUL,
                    'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED,
                    'verified_at' => $paidAt,
                    'failure_code' => 'provider_transaction_reference_conflict',
                ])->save();
                $this->requireReconciliation($invoice, $payment, 'provider_transaction_reference_conflict');
                $this->audit($payment, 'subscription.payment.reconciliation_required', [
                    'invoice_id' => $invoice->id,
                    'reason_code' => 'provider_transaction_reference_conflict',
                    'amount_rupiah' => $payment->amount,
                    'currency' => 'IDR',
                ]);

                return false;
            }

            $payment->forceFill([
                'status' => SubscriptionPaymentStatus::SUCCESSFUL,
                'verified_at' => $paidAt,
                'provider_transaction_id' => $transactionId,
                'provider_amount' => $evidence['providerAmount'],
                'provider_currency' => $evidence['providerCurrency'],
            ])->save();

            if (($invoice->purpose === SubscriptionInvoicePurpose::SCHEDULED_PLAN_CHANGE && ! $scheduledTargetMatches)
                || ($invoiceScheduleKey !== null && $invoiceScheduleKey !== $scheduleKey)) {
                $this->requireReconciliation($invoice, $payment, 'schedule_identity_mismatch');
                $this->audit($payment, 'subscription.payment.schedule_identity_mismatch', [
                    'invoice_id' => $invoice->id,
                    'subscription_id' => $subscription->id,
                    'invoice_schedule_key' => $invoiceScheduleKey,
                    'current_schedule_key' => $scheduleKey,
                    'amount_rupiah' => $payment->amount,
                    'currency' => 'IDR',
                ]);

                return false;
            }

            if ($evidence['providerAmount'] !== $invoice->total_amount
                || $evidence['providerCurrency'] !== 'IDR'
                || ! $this->allowedPaymentType($payment, $evidence['paymentType'])) {
                $this->requireReconciliation($invoice, $payment, 'settlement_amount_or_method_mismatch');
                $this->audit($payment, 'subscription.payment.settlement_requires_review', [
                    'invoice_id' => $invoice->id,
                    'requested_amount_rupiah' => $invoice->total_amount,
                    'provider_amount_rupiah' => $evidence['providerAmount'],
                    'provider_currency' => $evidence['providerCurrency'],
                ]);

                return false;
            }

            $targetPrice = $invoice->price()->first();
            if ($targetPrice === null) {
                $this->requireReconciliation($invoice, $payment, 'price_reference_missing');

                return false;
            }

            $priceBeforeApplication = $subscription->price()->with('plan')->first();
            $isScheduledDowngrade = $scheduledTargetMatches
                && $this->isPlanDowngrade($priceBeforeApplication, $targetPrice);

            $activation = $this->activationPeriod($cafe, $subscription, $invoice, $payment, $paidAt, $targetPrice);
            if ($activation === null) {
                $payment->forceFill([
                    'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED,
                    'failure_code' => 'subscription_conflict',
                ])->save();
                $this->requireReconciliation($invoice, $payment, 'subscription_conflict');
                $this->audit($payment, 'subscription.payment.subscription_conflict', [
                    'invoice_id' => $invoice->id,
                    'amount_rupiah' => $payment->amount,
                    'currency' => 'IDR',
                ]);

                return false;
            }

            if ($alreadyVerifiedForFuturePeriod && $invoice->period_starts_at?->isFuture()) {
                return true;
            }

            if (! $alreadyVerifiedForFuturePeriod
                && ! $activation['new_subscription']
                && $invoice->period_starts_at?->isFuture()) {
                $invoice->forceFill([
                    'status' => SubscriptionInvoiceStatus::PAID,
                    'paid_at' => $paidAt,
                ])->save();
                $this->audit($payment, 'subscription.payment.verified_for_future_period', [
                    'invoice_id' => $invoice->id,
                    'subscription_id' => $subscription->id,
                    'amount_rupiah' => $payment->amount,
                    'currency' => 'IDR',
                    'paid_at' => $paidAt->toISOString(),
                    'period_starts_at' => $invoice->period_starts_at?->toISOString(),
                ]);

                return true;
            }

            $targetPriceId = (int) $targetPrice->id;
            $appliedScheduleKey = $scheduledTargetMatches ? $scheduleKey : null;

            $appliedSubscription = $activation['subscription'];
            if ($activation['new_subscription']) {
                $appliedSubscription = new Subscription;
                $appliedSubscription->forceFill([
                    'cafe_id' => $cafe->id,
                    'subscription_plan_price_id' => $targetPriceId,
                    'status' => SubscriptionStatus::ACTIVE,
                    'current_period_starts_at' => $activation['startsAt'],
                    'current_period_ends_at' => $activation['endsAt'],
                    'billing_anchor_day' => $activation['anchorDay'],
                    'cancel_at_period_end' => false,
                ])->save();
            } else {
                $beforeStatus = $subscription->status->value;
                if ((int) $subscription->subscription_plan_price_id !== $targetPriceId) {
                    $subscription->forceFill([
                        'scheduled_subscription_plan_price_id' => $targetPriceId,
                        'scheduled_plan_change_at' => $activation['startsAt'],
                        'scheduled_plan_change_key' => $appliedScheduleKey,
                    ])->save();
                    $subscription->applyVerifiedScheduledPrice($targetPriceId, $appliedScheduleKey);
                } elseif ($subscription->scheduled_subscription_plan_price_id !== null) {
                    $subscription->forceFill([
                        'scheduled_subscription_plan_price_id' => null,
                        'scheduled_plan_change_at' => null,
                    ])->save();
                }

                $subscription->applyVerifiedPayment($payment, [
                    'status' => SubscriptionStatus::ACTIVE,
                    'current_period_starts_at' => $activation['startsAt'],
                    'current_period_ends_at' => $activation['endsAt'],
                    'billing_anchor_day' => $activation['anchorDay'],
                    'grace_period_ends_at' => null,
                    'cancellation_scheduled_at' => null,
                    'cancel_at_period_end' => false,
                    'ended_at' => null,
                ]);
                $appliedSubscription = $subscription;

                if ($beforeStatus !== SubscriptionStatus::ACTIVE->value) {
                    $this->audit($payment, 'subscription.renewed', [
                        'invoice_id' => $invoice->id,
                        'subscription_id' => $subscription->id,
                        'status_before' => $beforeStatus,
                        'status_after' => SubscriptionStatus::ACTIVE->value,
                        'period_starts_at' => $activation['startsAt']->toISOString(),
                        'period_ends_at' => $activation['endsAt']->toISOString(),
                    ]);
                }
            }

            $invoice->forceFill([
                'status' => SubscriptionInvoiceStatus::PAID,
                'paid_at' => $paidAt,
            ])->save();
            $payment->forceFill([
                'application_status' => SubscriptionPaymentApplicationStatus::APPLIED,
                'applied_subscription_id' => $appliedSubscription->id,
                'subscription_applied_at' => now()->utc(),
                'failure_code' => null,
            ])->save();
            $this->audit($payment, 'subscription.payment.verified_and_applied', [
                'invoice_id' => $invoice->id,
                'subscription_id' => $appliedSubscription->id,
                'amount_rupiah' => $payment->amount,
                'currency' => 'IDR',
                'paid_at' => $paidAt->toISOString(),
            ]);
            $selectedPromotionIds = [];
            if ($appliedScheduleKey !== null && $isScheduledDowngrade) {
                if ($invoiceScheduleKey === $appliedScheduleKey) {
                    $selectedPromotionIds = $this->promotionSelections->selectionsForApplication(
                        $subscription,
                        $appliedScheduleKey,
                        $cafe,
                        $this->promotionSelections->targetPlanSlotLimit($targetPrice),
                    );
                } else {
                    $this->audit($payment, 'subscription.downgrade.promotion_selection_skipped', [
                        'invoice_id' => $invoice->id,
                        'subscription_id' => $subscription->id,
                        'schedule_key' => $appliedScheduleKey,
                        'reason_code' => 'invoice_schedule_identity_missing',
                    ]);
                }
            }
            $this->promotions->reconcileLockedCafe($cafe, $selectedPromotionIds);
            if ($appliedScheduleKey !== null) {
                if ($appliedSubscription->id !== $subscription->id) {
                    $subscription->forceFill([
                        'scheduled_subscription_plan_price_id' => null,
                        'scheduled_plan_change_at' => null,
                    ])->save();
                }
                $subscription->completeVerifiedScheduledChange($appliedScheduleKey);
            }

            return true;
        }, attempts: 3);
    }

    /** @return array{paidAt: CarbonImmutable, transactionId: string, providerAmount: ?int, providerCurrency: ?string, paymentType: string}|null */
    private function settlementEvidence(SubscriptionPayment $payment, array $providerStatus): ?array
    {
        $gross = $providerStatus['gross_amount'] ?? null;
        $providerOrderId = $providerStatus['order_id'] ?? null;
        $grossAmount = is_string($gross) && preg_match('/\A(0|[1-9][0-9]*)\.00\z/', $gross) === 1
            ? (int) explode('.', $gross, 2)[0]
            : null;
        $currency = $providerStatus['currency'] ?? null;
        $paymentType = $providerStatus['payment_type'] ?? null;
        if (! is_string($providerOrderId)
            || $providerOrderId !== $payment->provider_order_id
            || ($providerStatus['transaction_status'] ?? null) !== 'settlement'
            || (string) ($providerStatus['status_code'] ?? '') !== '200'
            || (isset($providerStatus['fraud_status']) && strtolower((string) $providerStatus['fraud_status']) !== 'accept')
            || ! is_string($currency)
            || ! is_string($paymentType)) {
            return null;
        }

        $transactionId = $providerStatus['transaction_id'] ?? null;
        $settlementTime = $providerStatus['settlement_time'] ?? null;
        if (! is_string($transactionId) || $transactionId === '' || ! is_string($settlementTime)) {
            return null;
        }

        return [
            'paidAt' => CarbonImmutable::parse($settlementTime, 'Asia/Jakarta')->utc(),
            'transactionId' => $transactionId,
            'providerAmount' => $grossAmount,
            'providerCurrency' => $currency,
            'paymentType' => $paymentType,
        ];
    }

    /** @return array{subscription: Subscription, new_subscription: bool, startsAt: CarbonImmutable, endsAt: CarbonImmutable, anchorDay: int}|null */
    private function activationPeriod(
        Cafe $cafe,
        Subscription $subscription,
        SubscriptionInvoice $invoice,
        SubscriptionPayment $payment,
        CarbonImmutable $paidAt,
        SubscriptionPlanPrice $invoicePrice,
    ): ?array {
        $status = $subscription->status;
        if ($status === SubscriptionStatus::CANCELED) {
            return null;
        }
        if (in_array($status, [SubscriptionStatus::PENDING_PAYMENT, SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE], true)) {
            if (in_array($status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE], true)) {
                $graceEnd = $subscription->grace_period_ends_at
                    ?? $subscription->current_period_ends_at?->addDays((int) config('subscriptions.grace_period_days', 7));
                if ($graceEnd !== null && $paidAt->greaterThan($graceEnd)) {
                    $this->lifecycle->processSubscription((int) $subscription->id);
                    $subscription->refresh();
                    if ($subscription->status !== SubscriptionStatus::EXPIRED) {
                        return null;
                    }
                    $status = SubscriptionStatus::EXPIRED;
                }
            }

            if ($status === SubscriptionStatus::EXPIRED) {
                return $this->newActivationAfterGrace($cafe, $subscription, $invoice, $paidAt);
            }

            $verifiedPayment = new VerifiedSubscriptionPaymentRecord($payment, (int) $subscription->id);
            try {
                $period = $this->lifecycle->prepareVerifiedPaymentPeriod(
                    $subscription,
                    $verifiedPayment,
                    $invoice->total_amount,
                    $invoicePrice,
                );
            } catch (ValidationException) {
                return null;
            }

            if ($status !== SubscriptionStatus::PENDING_PAYMENT
                && ($invoice->period_starts_at?->equalTo($period['startsAt']) !== true
                    || $invoice->period_ends_at?->equalTo($period['endsAt']) !== true)) {
                return null;
            }

            return [
                'subscription' => $subscription,
                'new_subscription' => false,
                'startsAt' => $period['startsAt'],
                'endsAt' => $period['endsAt'],
                'anchorDay' => $period['billingAnchorDay'],
            ];
        }

        if ($status === SubscriptionStatus::EXPIRED) {
            return $this->newActivationAfterGrace($cafe, $subscription, $invoice, $paidAt);
        }

        return null;
    }

    /** @return array{subscription: Subscription, new_subscription: bool, startsAt: CarbonImmutable, endsAt: CarbonImmutable, anchorDay: int}|null */
    private function newActivationAfterGrace(
        Cafe $cafe,
        Subscription $subscription,
        SubscriptionInvoice $invoice,
        CarbonImmutable $paidAt,
    ): ?array {
        if ($subscription->status === SubscriptionStatus::CANCELED) {
            return null;
        }
        $effective = Subscription::query()->where('cafe_id', $cafe->id)
            ->whereIn('status', ['pending_payment', 'trialing', 'active', 'past_due'])
            ->exists();
        if ($effective || ! $cafe->canReceiveNewOperations()) {
            return null;
        }

        $graceEnd = $subscription->current_period_ends_at?->addDays((int) config('subscriptions.grace_period_days', 7));
        $withinGrace = $graceEnd !== null && $paidAt->lessThanOrEqualTo($graceEnd);
        $startsAt = $withinGrace && $subscription->current_period_ends_at !== null
            ? $subscription->current_period_ends_at->toImmutable()->utc()
            : $paidAt->utc();
        $anchorDay = $withinGrace && $subscription->billing_anchor_day !== null
            ? $subscription->billing_anchor_day
            : $startsAt->day;

        return [
            'subscription' => $subscription,
            'new_subscription' => true,
            'startsAt' => $startsAt,
            'endsAt' => $this->lifecycle->periodEnd($startsAt, $invoice->billing_interval, $anchorDay),
            'anchorDay' => $anchorDay,
        ];
    }

    private function allowedPaymentType(SubscriptionPayment $payment, string $providerType): bool
    {
        if ($payment->payment_method === 'manual_bank_transfer') {
            return $payment->provider === 'manual_bank_transfer' && $providerType === 'manual_bank_transfer';
        }

        return $payment->payment_method === 'qris'
            ? $providerType === 'qris'
            : in_array($providerType, ['bank_transfer', 'echannel', 'permata_va', 'bca_va', 'bni_va', 'bri_va', 'cimb_va', 'danamon_va', 'bsi_va', 'seabank_va', 'saqu_va'], true);
    }

    private function scheduleKeyFromCycle(string $cycleKey): ?string
    {
        if (preg_match('/\:schedule\:([0-9a-f-]{36})(?:\:retry\:\d+)?\z/i', $cycleKey, $matches) !== 1) {
            return null;
        }

        return strtolower($matches[1]);
    }

    private function isPlanDowngrade(?SubscriptionPlanPrice $currentPrice, SubscriptionPlanPrice $targetPrice): bool
    {
        $currentPlan = $currentPrice?->plan()->first();
        $targetPlan = $targetPrice->plan()->first();

        return $currentPlan !== null && $targetPlan !== null
            && $targetPlan->sort_order < $currentPlan->sort_order;
    }

    private function requireReconciliation(SubscriptionInvoice $invoice, SubscriptionPayment $payment, string $reason): void
    {
        if ($payment->status !== SubscriptionPaymentStatus::SUCCESSFUL) {
            $payment->forceFill(['status' => SubscriptionPaymentStatus::RECONCILIATION_REQUIRED])->save();
        }
        $payment->forceFill([
            'application_status' => SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED,
            'failure_code' => $reason,
        ])->save();
        if (in_array($invoice->status, [SubscriptionInvoiceStatus::ISSUED, SubscriptionInvoiceStatus::EXPIRED, SubscriptionInvoiceStatus::VOIDED], true)) {
            $invoice->forceFill(['status' => SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED])->save();
        }
    }

    /** @param array<string, mixed> $metadata */
    private function audit(SubscriptionPayment $payment, string $action, array $metadata): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => null,
            'action' => $action,
            'target_type' => SubscriptionPayment::class,
            'target_id' => (string) $payment->id,
            'metadata' => $metadata,
        ]);
    }
}

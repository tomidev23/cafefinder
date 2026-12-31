<?php

namespace App\Services;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionInvoicePurpose;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSubscriptionReceivingAccount;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SubscriptionInvoiceEngine
{
    public function __construct(
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly SubscriptionDowngradePromotionSelectionService $promotionSelections,
        private readonly SubscriptionScheduleInvoiceGuard $scheduleInvoiceGuard,
    ) {}

    public function issue(
        User $authenticatedOwner,
        string $planSlug,
        BillingInterval $interval,
        string $idempotencyKey,
    ): SubscriptionInvoice {
        $this->assertBillingAvailable();

        $effectiveId = Subscription::query()
            ->whereHas('cafe', fn ($query) => $query->where('owner_id', $authenticatedOwner->id))
            ->whereIn('status', ['pending_payment', 'trialing', 'active', 'past_due'])
            ->value('id');
        if ($effectiveId !== null) {
            $this->lifecycle->processSubscription((int) $effectiveId);
        }

        return DB::transaction(function () use ($authenticatedOwner, $planSlug, $interval, $idempotencyKey): SubscriptionInvoice {
            $owner = User::query()->lockForUpdate()->findOrFail($authenticatedOwner->id);
            if ($owner->role !== 'owner' || $owner->deactivated_at !== null || ! $owner->hasVerifiedEmail()) {
                abort(403);
            }

            $cafe = Cafe::query()->where('owner_id', $owner->id)->lockForUpdate()->firstOrFail();
            $idempotent = SubscriptionInvoice::query()
                ->where('cafe_id', $cafe->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($idempotent instanceof SubscriptionInvoice) {
                if ($idempotent->plan_slug_snapshot !== $planSlug
                    || $idempotent->billing_interval !== $interval) {
                    $this->reject('Kunci idempotensi sudah digunakan untuk permintaan invoice yang berbeda.');
                }

                return $idempotent;
            }

            $candidatePlan = SubscriptionPlan::query()->where('slug', $planSlug)->first();
            if (! $candidatePlan instanceof SubscriptionPlan) {
                $this->reject('Paket yang dipilih tidak tersedia.');
            }

            $subscription = Subscription::query()
                ->where('cafe_id', $cafe->id)
                ->whereIn('status', ['pending_payment', 'trialing', 'active', 'past_due'])
                ->lockForUpdate()
                ->first();

            if ($subscription instanceof Subscription) {
                $subscription->loadMissing(['price.plan', 'scheduledPrice.plan']);
                if ($subscription->status === SubscriptionStatus::TRIALING) {
                    $this->reject('Konversi trial belum dapat ditagihkan sebelum trial berakhir.');
                }

                if ($subscription->status === SubscriptionStatus::PENDING_PAYMENT) {
                    if ($candidatePlan->status->value !== 'active') {
                        $this->reject('Paket yang dipilih tidak tersedia.');
                    }

                    $price = $this->currentPrice($candidatePlan, $interval);
                    if ((int) $subscription->subscription_plan_price_id !== (int) $price->id) {
                        $this->reject('Selesaikan atau biarkan kedaluwarsa invoice awal sebelum memilih paket lain.');
                    }
                } else {
                    $contractedPrice = $subscription->price;
                    if (! $contractedPrice instanceof SubscriptionPlanPrice) {
                        $this->reject('Harga kontrak subscription tidak ditemukan; diperlukan rekonsiliasi sebelum invoice dibuat.');
                    }

                    $sameContract = (int) $contractedPrice->subscription_plan_id === (int) $candidatePlan->id
                        && $contractedPrice->billing_interval === $interval;
                    if ($sameContract && $subscription->scheduledPrice === null) {
                        $price = $contractedPrice;
                    } else {
                        if ($candidatePlan->status->value !== 'active') {
                            $this->reject('Paket yang dipilih tidak tersedia.');
                        }

                        $price = $this->currentPrice($candidatePlan, $interval);
                        $this->assertNoOutstandingRenewalInvoiceForTargetChange($subscription, $price);
                        $this->scheduleTargetIfNeeded($owner, $subscription, $candidatePlan, $price, $interval);
                        $subscription->refresh()->loadMissing(['price.plan', 'scheduledPrice.plan']);
                    }
                    $price = $this->lifecycle->renewalPrice($subscription);
                }
            } else {
                if ($candidatePlan->status->value !== 'active') {
                    $this->reject('Paket yang dipilih tidak tersedia.');
                }

                $price = $this->currentPrice($candidatePlan, $interval);
                if (! $cafe->canReceiveNewOperations()) {
                    $this->reject('Gerai harus aktif, approved, dan memiliki owner aktif untuk memulai langganan.');
                }

                $subscription = new Subscription;
                $subscription->forceFill([
                    'cafe_id' => $cafe->id,
                    'subscription_plan_price_id' => $price->id,
                    'status' => SubscriptionStatus::PENDING_PAYMENT,
                    'cancel_at_period_end' => false,
                ])->save();
            }

            $periodStart = null;
            $periodEnd = null;
            $purpose = $this->purposeFor($cafe, $subscription);

            if (in_array($subscription->status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE], true)) {
                if ($subscription->cancel_at_period_end) {
                    $this->reject('Invoice renewal tidak tersedia ketika pembatalan akhir periode dijadwalkan.');
                }
                $periodStart = $subscription->current_period_ends_at;
                $anchor = $subscription->billing_anchor_day;
                if ($periodStart === null || $anchor === null) {
                    $this->reject('Periode atau billing anchor subscription belum dapat direkonsiliasi.');
                }
                $periodEnd = $this->lifecycle->periodEnd($periodStart->toImmutable()->utc(), $price->billing_interval, $anchor);
            }

            $scheduleKey = $subscription->scheduled_plan_change_key;
            if ($subscription->scheduledPrice !== null && $scheduleKey === null) {
                $this->reject('Identitas jadwal perubahan paket belum dapat direkonsiliasi.');
            }

            $baseCycleKey = $periodStart === null
                ? $purpose->value.':'.$price->id
                : 'period:'.$periodStart->utc()->format('YmdHis').':'.$price->id
                    .($scheduleKey === null ? '' : ':schedule:'.$scheduleKey);

            $cycleInvoices = SubscriptionInvoice::query()
                ->where('subscription_id', $subscription->id)
                ->where(function ($query) use ($baseCycleKey): void {
                    $query->where('cycle_key', $baseCycleKey)
                        ->orWhere('cycle_key', 'like', $baseCycleKey.':retry:%');
                })
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();
            $existingCycle = $cycleInvoices->first();
            if ($existingCycle instanceof SubscriptionInvoice
                && ! in_array($existingCycle->status, [SubscriptionInvoiceStatus::EXPIRED, SubscriptionInvoiceStatus::VOIDED], true)) {
                return $existingCycle;
            }
            $cycleKey = $existingCycle === null
                ? $baseCycleKey
                : $baseCycleKey.':retry:'.($cycleInvoices->count());

            $basisPoints = $this->taxRateBasisPoints();
            $subtotal = (int) $price->amount;
            $tax = intdiv(($subtotal * $basisPoints) + 5000, 10000);
            $expiresAt = now()->utc()->addMinutes(max(5, min(10080, (int) config('subscription_billing.invoice_expiration_minutes', 60))));
            $invoice = new SubscriptionInvoice;
            $invoice->forceFill([
                'cafe_id' => $cafe->id,
                'subscription_id' => $subscription->id,
                'subscription_plan_price_id' => $price->id,
                'invoice_number' => $this->invoiceNumber(),
                'idempotency_key' => $idempotencyKey,
                'cycle_key' => $cycleKey,
                'purpose' => $purpose,
                'status' => SubscriptionInvoiceStatus::ISSUED,
                'plan_slug_snapshot' => $price->plan->slug,
                'plan_name_snapshot' => $price->plan->name,
                'price_version_snapshot' => $price->version,
                'billing_interval' => $price->billing_interval,
                'currency' => 'IDR',
                'subtotal_amount' => $subtotal,
                'tax_rate_basis_points' => $basisPoints,
                'tax_amount' => $tax,
                'total_amount' => $subtotal + $tax,
                'period_starts_at' => $periodStart,
                'period_ends_at' => $periodEnd,
                'issued_at' => now()->utc(),
                'due_at' => $expiresAt,
                'expires_at' => $expiresAt,
            ])->save();
            $invoice->refresh();

            PlatformAuditLog::query()->create([
                'actor_id' => $owner->id,
                'action' => 'subscription.invoice.issued',
                'target_type' => SubscriptionInvoice::class,
                'target_id' => (string) $invoice->id,
                'metadata' => [
                    'purpose' => $purpose->value,
                    'currency' => 'IDR',
                    'total_amount_rupiah' => $invoice->total_amount,
                    'plan_slug' => $price->plan->slug,
                    'billing_interval' => $price->billing_interval->value,
                ],
            ]);

            return $invoice;
        }, attempts: 3);
    }

    private function scheduleTargetIfNeeded(
        User $owner,
        Subscription $subscription,
        SubscriptionPlan $targetPlan,
        SubscriptionPlanPrice $requestedPrice,
        BillingInterval $interval,
    ): void {
        $currentPrice = $subscription->price;
        $currentPlan = $currentPrice?->plan;
        if ($currentPlan?->id === $targetPlan->id
            && $currentPrice?->billing_interval === $interval
            && (int) $currentPrice?->id === (int) $requestedPrice->id
            && $subscription->scheduledPrice === null) {
            return;
        }

        if ($subscription->cancel_at_period_end || $subscription->current_period_ends_at === null) {
            $this->reject('Perubahan paket tidak dapat dijadwalkan pada subscription ini.');
        }

        $targetPrice = $this->currentPrice($targetPlan, $interval);
        if ($subscription->scheduledPrice !== null
            && (int) $subscription->scheduledPrice->subscription_plan_id === (int) $targetPlan->id
            && $subscription->scheduledPrice->billing_interval === $interval
            && (int) $subscription->scheduledPrice->id === (int) $targetPrice->id) {
            if ($subscription->scheduled_plan_change_key === null) {
                $this->reject('Identitas jadwal perubahan paket belum dapat direkonsiliasi.');
            }

            return;
        }

        $this->scheduleInvoiceGuard->assertNoUnresolvedInvoiceForChange($subscription);
        $this->promotionSelections->invalidateSchedule($subscription, $owner, 'schedule_replaced');

        $before = [
            'target_price_id' => $subscription->scheduled_subscription_plan_price_id,
            'effective_at' => $subscription->scheduled_plan_change_at?->toISOString(),
            'schedule_key' => $subscription->scheduled_plan_change_key,
        ];
        $subscription->forceFill([
            'scheduled_subscription_plan_price_id' => $targetPrice->id,
            'scheduled_plan_change_at' => $subscription->current_period_ends_at,
            'scheduled_plan_change_key' => (string) Str::uuid(),
        ])->save();

        PlatformAuditLog::query()->create([
            'actor_id' => $owner->id,
            'action' => $before['target_price_id'] === null
                ? 'subscription.plan_change.scheduled'
                : 'subscription.plan_change.target_changed',
            'target_type' => Subscription::class,
            'target_id' => (string) $subscription->id,
            'metadata' => [
                'before_price_id' => $before['target_price_id'],
                'after_price_id' => $targetPrice->id,
                'effective_at' => $subscription->scheduled_plan_change_at?->toISOString(),
                'previous_schedule_key' => $before['schedule_key'],
                'schedule_key' => $subscription->scheduled_plan_change_key,
                'billing_interval' => $interval->value,
            ],
        ]);
    }

    private function assertNoOutstandingRenewalInvoiceForTargetChange(
        Subscription $subscription,
        SubscriptionPlanPrice $requestedPrice,
    ): void {
        $scheduledPriceId = $subscription->scheduled_subscription_plan_price_id;
        $currentTargetId = $scheduledPriceId ?? $subscription->subscription_plan_price_id;

        if ((int) $currentTargetId === (int) $requestedPrice->id || $subscription->current_period_ends_at === null) {
            return;
        }

        $this->scheduleInvoiceGuard->assertNoUnresolvedInvoiceForChange($subscription);
    }

    private function currentPrice(SubscriptionPlan $plan, BillingInterval $interval): SubscriptionPlanPrice
    {
        $price = SubscriptionPlanPrice::query()
            ->where('subscription_plan_id', $plan->id)
            ->where('currency', 'IDR')
            ->where('billing_interval', $interval->value)
            ->where('is_available', true)
            ->where('effective_from', '<=', now())
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', now()))
            ->orderByDesc('version')
            ->first();

        if (! $price instanceof SubscriptionPlanPrice) {
            $this->reject('Harga paket aktif tidak tersedia untuk interval tersebut.');
        }

        return $price->load('plan');
    }

    private function purposeFor(Cafe $cafe, Subscription $subscription): SubscriptionInvoicePurpose
    {
        if ($subscription->status === SubscriptionStatus::ACTIVE || $subscription->status === SubscriptionStatus::PAST_DUE) {
            return $subscription->scheduledPrice !== null
                ? SubscriptionInvoicePurpose::SCHEDULED_PLAN_CHANGE
                : SubscriptionInvoicePurpose::RENEWAL;
        }

        if ($subscription->status === SubscriptionStatus::PENDING_PAYMENT) {
            $hasPriorTrial = Subscription::query()->where('cafe_id', $cafe->id)->whereNotNull('trial_starts_at')->exists();
            if ($hasPriorTrial) {
                return SubscriptionInvoicePurpose::TRIAL_CONVERSION;
            }

            $hasPriorSubscription = Subscription::query()
                ->where('cafe_id', $cafe->id)
                ->where('id', '<>', $subscription->id)
                ->exists();

            return $hasPriorSubscription
                ? SubscriptionInvoicePurpose::REACTIVATION
                : SubscriptionInvoicePurpose::INITIAL_PURCHASE;
        }

        return SubscriptionInvoicePurpose::REACTIVATION;
    }

    private function taxRateBasisPoints(): int
    {
        $configured = config('subscription_billing.tax_rate_basis_points');
        if ((! is_int($configured) && ! is_string($configured))
            || preg_match('/\A(?:0|[1-9][0-9]{0,4})\z/', (string) $configured) !== 1
            || (int) $configured > 10000) {
            $this->reject('Tarif pajak subscription belum dikonfigurasi secara sah; invoice belum dapat diterbitkan.');
        }

        return (int) $configured;
    }

    private function assertBillingAvailable(): void
    {
        if (! config('subscription_billing.enabled')) {
            abort(503, 'Subscription billing belum diaktifkan.');
        }

        $manualPaymentsEnabled = (bool) config('subscription_billing.manual_payments_enabled', false)
            && PlatformSubscriptionReceivingAccount::query()->where('is_active', true)->exists();
        $productionMode = (bool) config('subscription_billing.midtrans.is_production');
        $livePaymentsEnabled = (bool) config('subscription_billing.midtrans.live_payments_enabled');
        if (! $manualPaymentsEnabled && (($productionMode && (! $livePaymentsEnabled || app()->environment() !== 'production'))
            || (app()->environment() === 'production' && (! $productionMode || ! $livePaymentsEnabled)))) {
            abort(503, 'Midtrans production billing belum diotorisasi.');
        }
    }

    private function invoiceNumber(): string
    {
        return 'CF-'.now()->utc()->format('Ymd').'-'.Str::upper(Str::random(12));
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['billing' => $message]);
    }
}

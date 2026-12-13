<?php

namespace App\Models;

use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionStatus;
use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    protected $guarded = ['*'];

    private bool $applyingVerifiedPrice = false;

    private ?int $verifiedPriceId = null;

    private bool $applyingVerifiedPayment = false;

    /** @return BelongsTo<Cafe, $this> */
    public function cafe(): BelongsTo
    {
        return $this->belongsTo(Cafe::class);
    }

    /** @return BelongsTo<SubscriptionPlanPrice, $this> */
    public function price(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlanPrice::class, 'subscription_plan_price_id');
    }

    /** @return BelongsTo<SubscriptionPlanPrice, $this> */
    public function scheduledPrice(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlanPrice::class, 'scheduled_subscription_plan_price_id');
    }

    /** @return HasMany<SubscriptionInvoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(SubscriptionInvoice::class);
    }

    /** @return HasMany<SubscriptionDowngradePromotionSelection, $this> */
    public function downgradePromotionSelections(): HasMany
    {
        return $this->hasMany(SubscriptionDowngradePromotionSelection::class);
    }

    protected static function booted(): void
    {
        static::updating(function (self $subscription): void {
            foreach (['cafe_id'] as $immutableAttribute) {
                if ($subscription->isDirty($immutableAttribute)) {
                    throw new LogicException('A subscription identity and price version cannot be changed in place.');
                }
            }

            if ($subscription->isDirty('subscription_plan_price_id')
                && (! $subscription->applyingVerifiedPrice
                    || $subscription->verifiedPriceId !== (int) $subscription->subscription_plan_price_id
                    || DB::transactionLevel() < 1)) {
                throw new LogicException('A subscription plan price can only change after a verified, scheduled payment.');
            }

            if ($subscription->isDirty('billing_anchor_day')) {
                $anchorDay = $subscription->billing_anchor_day;

                if ($subscription->getRawOriginal('billing_anchor_day') !== null
                    || ($anchorDay !== null && ($anchorDay < 1 || $anchorDay > 31))) {
                    throw new InvalidArgumentException('A persisted billing anchor cannot be changed and must be between 1 and 31.');
                }
            }

            $hasScheduledPrice = $subscription->scheduled_subscription_plan_price_id !== null;
            $hasScheduledAt = $subscription->scheduled_plan_change_at !== null;

            if ($hasScheduledPrice !== $hasScheduledAt
                || ($subscription->cancel_at_period_end && $hasScheduledPrice)) {
                throw new LogicException('Scheduled downgrade fields must be paired and cannot conflict with cancellation.');
            }

            if (! $subscription->isDirty('status')) {
                return;
            }

            $previous = SubscriptionStatus::tryFrom((string) $subscription->getRawOriginal('status'));
            $next = $subscription->status;

            if ($previous === null || ! $previous->canTransitionTo($next)) {
                if (! $subscription->applyingVerifiedPayment) {
                    throw new LogicException('Illegal subscription status transition.');
                }
            }
        });

        static::deleting(fn (): never => throw new LogicException('Subscription history cannot be deleted.'));
    }

    public function applyVerifiedScheduledPrice(int $priceId, ?string $scheduleKey = null): void
    {
        if ((int) $this->scheduled_subscription_plan_price_id !== $priceId || DB::transactionLevel() < 1) {
            throw new LogicException('A plan price can only be applied from its verified scheduled target in a transaction.');
        }

        if ($this->scheduled_plan_change_key !== null && $this->scheduled_plan_change_key !== $scheduleKey) {
            throw new LogicException('A scheduled plan price must be applied with its matching schedule identity.');
        }

        $this->applyingVerifiedPrice = true;
        $this->verifiedPriceId = $priceId;
        $this->forceFill([
            'subscription_plan_price_id' => $priceId,
            'scheduled_subscription_plan_price_id' => null,
            'scheduled_plan_change_at' => null,
        ])->save();
        $this->verifiedPriceId = null;
        $this->applyingVerifiedPrice = false;
    }

    public function completeVerifiedScheduledChange(string $scheduleKey): void
    {
        if (DB::transactionLevel() < 1
            || $this->scheduled_plan_change_key !== $scheduleKey
            || $this->scheduled_subscription_plan_price_id !== null
            || $this->scheduled_plan_change_at !== null) {
            throw new LogicException('A schedule identity can only be cleared after its verified change is completed.');
        }

        $this->forceFill(['scheduled_plan_change_key' => null])->save();
    }

    /** @param array<string, mixed> $attributes */
    public function applyVerifiedPayment(SubscriptionPayment $payment, array $attributes): void
    {
        $invoice = $payment->invoice;
        $billingAnchorDay = $attributes['billing_anchor_day'] ?? $this->billing_anchor_day;
        if (DB::transactionLevel() < 1
            || $payment->status?->value !== 'successful'
            || $payment->verified_at === null
            || $payment->provider_transaction_id === null
            || $payment->provider_amount !== $payment->amount
            || $payment->provider_currency !== 'IDR'
            || $payment->currency !== 'IDR'
            || $payment->application_status === SubscriptionPaymentApplicationStatus::APPLIED
            || ! $invoice instanceof SubscriptionInvoice
            || (int) $invoice->subscription_id !== (int) $this->id
            || (int) $invoice->total_amount !== (int) $payment->amount
            || $invoice->status === SubscriptionInvoiceStatus::VOIDED
            || ($invoice->status === SubscriptionInvoiceStatus::PAID
                && ($invoice->paid_at === null
                    || $payment->verified_at === null
                    || ! $invoice->paid_at->equalTo($payment->verified_at)
                    || $payment->application_status !== SubscriptionPaymentApplicationStatus::PENDING))
            || ($attributes['status'] ?? null) !== SubscriptionStatus::ACTIVE
            || ! isset($attributes['current_period_starts_at'], $attributes['current_period_ends_at'])
            || ! is_numeric($billingAnchorDay)
            || (int) $billingAnchorDay < 1
            || (int) $billingAnchorDay > 31) {
            throw new LogicException('Only a provider-verified payment matching this invoice can advance a subscription.');
        }

        $this->applyingVerifiedPayment = true;
        try {
            $this->forceFill($attributes)->save();
        } finally {
            $this->applyingVerifiedPayment = false;
        }
    }

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'billing_anchor_day' => 'integer',
            'current_period_starts_at' => 'datetime',
            'current_period_ends_at' => 'datetime',
            'trial_starts_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'grace_period_ends_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
            'cancellation_scheduled_at' => 'datetime',
            'scheduled_plan_change_at' => 'datetime',
            'scheduled_plan_change_key' => 'string',
            'canceled_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }
}

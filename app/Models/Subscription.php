<?php

namespace App\Models;

use App\Enums\SubscriptionStatus;
use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;

class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    protected $guarded = ['*'];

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

    protected static function booted(): void
    {
        static::updating(function (self $subscription): void {
            foreach (['cafe_id', 'subscription_plan_price_id'] as $immutableAttribute) {
                if ($subscription->isDirty($immutableAttribute)) {
                    throw new LogicException('A subscription identity and price version cannot be changed in place.');
                }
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
                throw new LogicException('Illegal subscription status transition.');
            }
        });

        static::deleting(fn (): never => throw new LogicException('Subscription history cannot be deleted.'));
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
            'canceled_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }
}

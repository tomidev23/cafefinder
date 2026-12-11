<?php

namespace App\Models;

use App\Enums\BillingInterval;
use Database\Factories\SubscriptionPlanPriceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use LogicException;

class SubscriptionPlanPrice extends Model
{
    /** @use HasFactory<SubscriptionPlanPriceFactory> */
    use HasFactory;

    protected $fillable = [
        'subscription_plan_id', 'currency', 'billing_interval', 'version', 'amount',
        'effective_from', 'effective_until', 'is_available',
    ];

    /** @return BelongsTo<SubscriptionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    protected static function booted(): void
    {
        static::saving(function (self $price): void {
            if ($price->amount < 1 || $price->version < 1 || $price->currency !== 'IDR') {
                throw new InvalidArgumentException('Subscription prices require a positive IDR amount and version.');
            }

            if ($price->effective_from === null) {
                throw new InvalidArgumentException('A price effective start is required.');
            }

            if ($price->effective_until !== null && $price->effective_until->lessThanOrEqualTo($price->effective_from)) {
                throw new InvalidArgumentException('The price effective period must end after it starts.');
            }
        });

        static::updating(function (self $price): void {
            foreach (['subscription_plan_id', 'currency', 'billing_interval', 'version', 'amount', 'effective_from'] as $immutableField) {
                if ($price->isDirty($immutableField)) {
                    throw new LogicException('A versioned subscription price is immutable; create a new version instead.');
                }
            }
        });

        static::deleting(fn (): never => throw new LogicException('Subscription price versions are retained.'));
    }

    protected function casts(): array
    {
        return [
            'billing_interval' => BillingInterval::class,
            'version' => 'integer',
            'amount' => 'integer',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
            'is_available' => 'boolean',
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SubscriptionDowngradePromotionSelection extends Model
{
    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('Downgrade selection history cannot be deleted.'));
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** @return BelongsTo<CafePromotion, $this> */
    public function promotion(): BelongsTo
    {
        return $this->belongsTo(CafePromotion::class, 'cafe_promotion_id');
    }

    /** @return BelongsTo<User, $this> */
    public function selectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'selected_by');
    }

    protected function casts(): array
    {
        return [
            'selected_at' => 'immutable_datetime',
            'deselected_at' => 'immutable_datetime',
        ];
    }
}

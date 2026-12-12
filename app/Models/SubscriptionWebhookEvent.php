<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SubscriptionWebhookEvent extends Model
{
    protected $guarded = ['*'];

    /** @return BelongsTo<SubscriptionPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $event): void {
            foreach (['provider', 'event_fingerprint', 'verification_status', 'received_at'] as $immutableField) {
                if ($event->isDirty($immutableField)) {
                    throw new LogicException('Webhook event identity is immutable.');
                }
            }
        });

        static::deleting(fn (): never => throw new LogicException('Webhook event history cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'received_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }
}

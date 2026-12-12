<?php

namespace App\Models;

use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class SubscriptionPayment extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['checkout_url'];

    /** @return BelongsTo<SubscriptionInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SubscriptionInvoice::class, 'subscription_invoice_id');
    }

    /** @return BelongsTo<Subscription, $this> */
    public function appliedSubscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class, 'applied_subscription_id');
    }

    /** @return HasMany<SubscriptionWebhookEvent, $this> */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(SubscriptionWebhookEvent::class);
    }

    protected static function booted(): void
    {
        static::updating(function (self $payment): void {
            foreach ([
                'subscription_invoice_id', 'reference', 'provider', 'provider_order_id',
                'idempotency_key', 'payment_method', 'currency', 'amount', 'provider_amount', 'provider_currency',
            ] as $immutableField) {
                if (in_array($immutableField, ['provider_amount', 'provider_currency'], true)
                    && $payment->getRawOriginal($immutableField) === null) {
                    continue;
                }

                if ($payment->isDirty($immutableField)) {
                    throw new LogicException('Subscription payment identity and amount are immutable.');
                }
            }

            if ($payment->isDirty('provider_transaction_id')
                && $payment->getRawOriginal('provider_transaction_id') !== null) {
                throw new LogicException('A verified provider transaction reference cannot be replaced.');
            }

            if ($payment->isDirty('status')) {
                $previous = SubscriptionPaymentStatus::tryFrom((string) $payment->getRawOriginal('status'));
                $next = $payment->status;
                $allowed = match ($previous) {
                    SubscriptionPaymentStatus::CREATING => [
                        SubscriptionPaymentStatus::PENDING,
                        SubscriptionPaymentStatus::SUCCESSFUL,
                        SubscriptionPaymentStatus::FAILED,
                        SubscriptionPaymentStatus::EXPIRED,
                        SubscriptionPaymentStatus::RECONCILIATION_REQUIRED,
                    ],
                    SubscriptionPaymentStatus::PENDING => [
                        SubscriptionPaymentStatus::SUCCESSFUL,
                        SubscriptionPaymentStatus::FAILED,
                        SubscriptionPaymentStatus::EXPIRED,
                        SubscriptionPaymentStatus::CANCELED,
                        SubscriptionPaymentStatus::RECONCILIATION_REQUIRED,
                    ],
                    SubscriptionPaymentStatus::FAILED,
                    SubscriptionPaymentStatus::EXPIRED,
                    SubscriptionPaymentStatus::CANCELED => [
                        SubscriptionPaymentStatus::SUCCESSFUL,
                        SubscriptionPaymentStatus::RECONCILIATION_REQUIRED,
                    ],
                    SubscriptionPaymentStatus::RECONCILIATION_REQUIRED => [
                        SubscriptionPaymentStatus::PENDING,
                        SubscriptionPaymentStatus::SUCCESSFUL,
                        SubscriptionPaymentStatus::FAILED,
                        SubscriptionPaymentStatus::EXPIRED,
                        SubscriptionPaymentStatus::CANCELED,
                    ],
                    default => [],
                };

                if (! in_array($next, $allowed, true)) {
                    throw new LogicException('Illegal subscription payment status transition.');
                }
            }
        });

        static::deleting(fn (): never => throw new LogicException('Subscription payment history cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'status' => SubscriptionPaymentStatus::class,
            'application_status' => SubscriptionPaymentApplicationStatus::class,
            'amount' => 'integer',
            'provider_amount' => 'integer',
            'checkout_url' => 'encrypted',
            'expires_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'subscription_applied_at' => 'immutable_datetime',
        ];
    }
}

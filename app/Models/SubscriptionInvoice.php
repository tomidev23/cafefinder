<?php

namespace App\Models;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionInvoicePurpose;
use App\Enums\SubscriptionInvoiceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class SubscriptionInvoice extends Model
{
    protected $guarded = ['*'];

    /** @return BelongsTo<Cafe, $this> */
    public function cafe(): BelongsTo
    {
        return $this->belongsTo(Cafe::class);
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** @return BelongsTo<SubscriptionPlanPrice, $this> */
    public function price(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlanPrice::class, 'subscription_plan_price_id');
    }

    /** @return HasMany<SubscriptionPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    protected static function booted(): void
    {
        static::updating(function (self $invoice): void {
            foreach ([
                'cafe_id', 'subscription_id', 'subscription_plan_price_id', 'invoice_number',
                'idempotency_key', 'cycle_key', 'purpose', 'plan_slug_snapshot',
                'plan_name_snapshot', 'price_version_snapshot', 'billing_interval', 'currency',
                'subtotal_amount', 'tax_rate_basis_points', 'tax_amount', 'total_amount',
                'period_starts_at', 'period_ends_at', 'issued_at', 'expires_at',
            ] as $immutableField) {
                if ($invoice->isDirty($immutableField)) {
                    throw new LogicException('Issued subscription invoice snapshots are immutable.');
                }
            }

            $previous = SubscriptionInvoiceStatus::tryFrom((string) $invoice->getRawOriginal('status'));
            $next = $invoice->status;
            $allowed = match ($previous) {
                SubscriptionInvoiceStatus::ISSUED => [
                    SubscriptionInvoiceStatus::PAID,
                    SubscriptionInvoiceStatus::EXPIRED,
                    SubscriptionInvoiceStatus::VOIDED,
                    SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED,
                ],
                SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED => [
                    SubscriptionInvoiceStatus::PAID,
                    SubscriptionInvoiceStatus::EXPIRED,
                    SubscriptionInvoiceStatus::VOIDED,
                ],
                SubscriptionInvoiceStatus::EXPIRED => [
                    SubscriptionInvoiceStatus::PAID,
                    SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED,
                ],
                SubscriptionInvoiceStatus::VOIDED => [
                    SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED,
                ],
                default => [],
            };

            if ($invoice->isDirty('status') && ! in_array($next, $allowed, true)) {
                throw new LogicException('Illegal subscription invoice status transition.');
            }
        });

        static::deleting(fn (): never => throw new LogicException('Subscription invoice history cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'purpose' => SubscriptionInvoicePurpose::class,
            'status' => SubscriptionInvoiceStatus::class,
            'billing_interval' => BillingInterval::class,
            'subtotal_amount' => 'integer',
            'tax_rate_basis_points' => 'integer',
            'tax_amount' => 'integer',
            'total_amount' => 'integer',
            'price_version_snapshot' => 'integer',
            'period_starts_at' => 'immutable_datetime',
            'period_ends_at' => 'immutable_datetime',
            'issued_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }
}

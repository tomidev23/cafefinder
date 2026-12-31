<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ManualSubscriptionPaymentSubmission extends Model
{
    protected $guarded = ['*'];

    /** @return BelongsTo<SubscriptionInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SubscriptionInvoice::class, 'subscription_invoice_id');
    }

    /** @return BelongsTo<SubscriptionPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }

    /** @return BelongsTo<Cafe, $this> */
    public function cafe(): BelongsTo
    {
        return $this->belongsTo(Cafe::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    protected function casts(): array
    {
        return [
            'account_number_snapshot' => 'encrypted',
            'transfer_date' => 'immutable_date',
            'transferred_amount' => 'integer',
            'verified_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $submission): void {
            foreach ([
                'subscription_invoice_id', 'subscription_payment_id', 'owner_id', 'cafe_id',
                'receiving_account_id', 'bank_name_snapshot', 'account_number_snapshot',
                'account_holder_name_snapshot', 'instructions_snapshot', 'transfer_reference',
                'transfer_date', 'transferred_amount', 'proof_key',
            ] as $field) {
                if ($submission->isDirty($field)) {
                    throw new LogicException('Manual payment evidence and receiving instructions are immutable.');
                }
            }

            if ($submission->getRawOriginal('status') !== 'pending_verification' && $submission->isDirty()) {
                throw new LogicException('A verified manual payment submission cannot be changed.');
            }
        });

        static::deleting(fn (): never => throw new LogicException('Manual payment submission history cannot be deleted.'));
    }
}

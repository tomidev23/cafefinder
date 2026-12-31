<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PlatformSubscriptionReceivingAccount extends Model
{
    protected $guarded = ['*'];

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected function casts(): array
    {
        return ['account_number' => 'encrypted', 'is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $account): void {
            foreach (['bank_name', 'account_number', 'account_holder_name', 'instructions', 'created_by'] as $field) {
                if ($account->isDirty($field)) {
                    throw new LogicException('Receiving account instructions are immutable; create a new account version.');
                }
            }
        });

        static::deleting(fn (): never => throw new LogicException('Receiving account history cannot be deleted.'));
    }
}

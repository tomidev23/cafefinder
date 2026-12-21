<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class CafeMerchantPaymentProfile extends Model
{
    use HasUlids;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['owner_declared_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('Merchant identity records are immutable.'));
        static::deleting(fn (): never => throw new LogicException('Merchant identity history is retained.'));
    }

    /** @return BelongsTo<Cafe, $this> */
    public function cafe(): BelongsTo
    {
        return $this->belongsTo(Cafe::class);
    }

    /** @return BelongsTo<User, $this> */
    public function declaredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'declared_by');
    }

    /** @return HasMany<MerchantQrisInstrument, $this> */
    public function instruments(): HasMany
    {
        return $this->hasMany(MerchantQrisInstrument::class, 'merchant_profile_id');
    }
}

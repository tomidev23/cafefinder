<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class MerchantQrisInstrument extends Model
{
    use HasUlids;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'instrument_version' => 'integer',
            'qr_decoded_at' => 'datetime',
            'activated_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('Merchant QRIS instrument history is retained.'));
    }

    /** @return BelongsTo<Cafe, $this> */
    public function cafe(): BelongsTo
    {
        return $this->belongsTo(Cafe::class);
    }

    /** @return BelongsTo<CafeMerchantPaymentProfile, $this> */
    public function merchantProfile(): BelongsTo
    {
        return $this->belongsTo(CafeMerchantPaymentProfile::class, 'merchant_profile_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}

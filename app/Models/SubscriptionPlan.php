<?php

namespace App\Models;

use App\Enums\SubscriptionPlanStatus;
use Database\Factories\SubscriptionPlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class SubscriptionPlan extends Model
{
    /** @use HasFactory<SubscriptionPlanFactory> */
    use HasFactory;

    protected $fillable = ['slug', 'name', 'eyebrow', 'description', 'status', 'sort_order'];

    /** @return HasMany<SubscriptionPlanPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(SubscriptionPlanPrice::class);
    }

    /** @return HasMany<SubscriptionPlanFeature, $this> */
    public function features(): HasMany
    {
        return $this->hasMany(SubscriptionPlanFeature::class);
    }

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('Subscription plans are retained; deactivate the plan instead.'));
    }

    protected function casts(): array
    {
        return ['status' => SubscriptionPlanStatus::class, 'sort_order' => 'integer'];
    }
}

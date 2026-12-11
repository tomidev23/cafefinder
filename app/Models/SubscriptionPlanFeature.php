<?php

namespace App\Models;

use App\Enums\SubscriptionFeatureCode;
use Database\Factories\SubscriptionPlanFeatureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class SubscriptionPlanFeature extends Model
{
    /** @use HasFactory<SubscriptionPlanFeatureFactory> */
    use HasFactory;

    protected $fillable = ['subscription_plan_id', 'feature_code', 'feature_value', 'is_implemented', 'sort_order'];

    /** @return BelongsTo<SubscriptionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function code(): SubscriptionFeatureCode
    {
        return SubscriptionFeatureCode::from((string) $this->getAttribute('feature_code'));
    }

    protected static function booted(): void
    {
        static::saving(function (self $feature): void {
            $rawCode = $feature->getAttributes()['feature_code'] ?? null;
            $code = $rawCode instanceof SubscriptionFeatureCode
                ? $rawCode
                : (is_string($rawCode) ? SubscriptionFeatureCode::tryFrom($rawCode) : null);

            if ($code === null) {
                throw new InvalidArgumentException('Unknown subscription feature code.');
            }

            if (! is_bool($feature->feature_value) && ! is_int($feature->feature_value)) {
                throw new InvalidArgumentException('Feature values must be boolean or integer.');
            }

            if (is_int($feature->feature_value) && $feature->feature_value < 0) {
                throw new InvalidArgumentException('Numeric feature values cannot be negative.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'feature_value' => 'json',
            'is_implemented' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}

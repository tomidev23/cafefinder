<?php

namespace App\Services;

use App\Enums\BillingInterval;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class SubscriptionCatalog
{
    /** @return list<array<string, mixed>> */
    public function publicPlans(): array
    {
        $plans = SubscriptionPlan::query()
            ->where('status', 'active')
            ->with([
                'prices' => fn (HasMany $query) => $query
                    ->where('currency', 'IDR')
                    ->where('is_available', true)
                    ->where('effective_from', '<=', now())
                    ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', now()))
                    ->orderByDesc('version'),
                'features' => fn (HasMany $query) => $query
                    ->where('is_implemented', true)
                    ->orderBy('sort_order')
                    ->orderBy('feature_code'),
            ])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return $plans
            ->map(function (SubscriptionPlan $plan): ?array {
                $monthly = $this->currentPrice($plan->prices, BillingInterval::MONTHLY);
                $annual = $this->currentPrice($plan->prices, BillingInterval::ANNUAL);

                if (! $monthly || ! $annual) {
                    return null;
                }

                $annualBaseline = $monthly->amount * 12;
                $annualSavings = max(0, $annualBaseline - $annual->amount);
                $discountPercent = $annualBaseline > 0
                    ? intdiv($annualSavings * 100, $annualBaseline)
                    : 0;

                return [
                    'slug' => $plan->slug,
                    'name' => $plan->name,
                    'eyebrow' => $plan->eyebrow,
                    'description' => $plan->description,
                    'sortOrder' => (int) $plan->sort_order,
                    'prices' => [
                        'monthly' => $this->priceData($monthly),
                        'annual' => $this->priceData($annual),
                    ],
                    'annualSavings' => (string) $annualSavings,
                    'annualDiscountPercent' => $discountPercent,
                    'features' => $plan->features
                        ->map(fn ($feature): array => [
                            'code' => $feature->code()->value,
                            'label' => $feature->code()->label(),
                            'value' => $feature->feature_value,
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function currentPrice(Collection $prices, BillingInterval $interval): ?SubscriptionPlanPrice
    {
        return $prices->first(fn (SubscriptionPlanPrice $price): bool => $price->billing_interval === $interval);
    }

    /** @return array{amount: string, currency: string, interval: string, version: int} */
    private function priceData(SubscriptionPlanPrice $price): array
    {
        return [
            'amount' => (string) $price->amount,
            'currency' => $price->currency,
            'interval' => $price->billing_interval->value,
            'version' => $price->version,
        ];
    }
}

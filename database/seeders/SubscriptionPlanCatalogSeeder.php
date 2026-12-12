<?php

namespace Database\Seeders;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionPlanStatus;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanFeature;
use App\Models\SubscriptionPlanPrice;
use Illuminate\Database\Seeder;
use RuntimeException;

class SubscriptionPlanCatalogSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $catalog = [
            [
                'slug' => 'starter',
                'name' => 'Starter',
                'eyebrow' => 'Paket dasar',
                'description' => 'Untuk menampilkan dan mengelola informasi gerai di CafeFinder.',
                'sort_order' => 10,
                'monthly' => 149_000,
                'annual' => 1_430_400,
                'features' => [
                    SubscriptionFeatureCode::CAFE_PROFILE->value => [true, true],
                    SubscriptionFeatureCode::MENU_MANAGEMENT->value => [true, true],
                    SubscriptionFeatureCode::OPERATING_HOURS->value => [true, true],
                ],
            ],
            [
                'slug' => 'growth',
                'name' => 'Growth',
                'eyebrow' => 'Paket pertumbuhan',
                'description' => 'Fitur khusus paket akan ditampilkan setelah tersedia dan terintegrasi.',
                'sort_order' => 20,
                'monthly' => 299_000,
                'annual' => 2_870_400,
                'features' => [
                    SubscriptionFeatureCode::CAFE_PROFILE->value => [true, true],
                    SubscriptionFeatureCode::MENU_MANAGEMENT->value => [true, true],
                    SubscriptionFeatureCode::OPERATING_HOURS->value => [true, true],
                    SubscriptionFeatureCode::HOMEPAGE_SPOTLIGHT->value => [true, true],
                    SubscriptionFeatureCode::MONTHLY_INSIGHTS->value => [true, true],
                    SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value => [1, true],
                ],
            ],
            [
                'slug' => 'pro',
                'name' => 'Pro',
                'eyebrow' => 'Paket lanjutan',
                'description' => 'Fitur khusus paket akan ditampilkan setelah tersedia dan terintegrasi.',
                'sort_order' => 30,
                'monthly' => 599_000,
                'annual' => 5_750_400,
                'features' => [
                    SubscriptionFeatureCode::CAFE_PROFILE->value => [true, true],
                    SubscriptionFeatureCode::MENU_MANAGEMENT->value => [true, true],
                    SubscriptionFeatureCode::OPERATING_HOURS->value => [true, true],
                    SubscriptionFeatureCode::HOMEPAGE_SPOTLIGHT->value => [true, true],
                    SubscriptionFeatureCode::MONTHLY_INSIGHTS->value => [true, true],
                    SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value => [3, true],
                    SubscriptionFeatureCode::SEARCH_PRIORITY->value => [true, true],
                    SubscriptionFeatureCode::WEEKLY_REPORTS->value => [true, true],
                    SubscriptionFeatureCode::WEEKLY_INSIGHTS->value => [true, true],
                ],
            ],
        ];

        foreach ($catalog as $planData) {
            $plan = SubscriptionPlan::query()->firstOrCreate(
                ['slug' => $planData['slug']],
                [
                    'name' => $planData['name'],
                    'eyebrow' => $planData['eyebrow'],
                    'description' => $planData['description'],
                    'status' => SubscriptionPlanStatus::ACTIVE,
                    'sort_order' => $planData['sort_order'],
                ],
            );

            foreach ([BillingInterval::MONTHLY, BillingInterval::ANNUAL] as $interval) {
                $amount = $planData[$interval === BillingInterval::MONTHLY ? 'monthly' : 'annual'];
                $price = SubscriptionPlanPrice::query()->firstOrCreate(
                    [
                        'subscription_plan_id' => $plan->id,
                        'currency' => 'IDR',
                        'billing_interval' => $interval,
                        'version' => 1,
                    ],
                    [
                        'amount' => $amount,
                        'effective_from' => now(),
                        'is_available' => true,
                    ],
                );

                if ($price->amount !== $amount) {
                    throw new RuntimeException(
                        "Price version 1 for {$plan->slug}/{$interval->value} already exists with a different amount. Add a new version instead of overwriting history.",
                    );
                }
            }

            foreach ($planData['features'] as $featureCode => [$value, $isImplemented]) {
                $feature = SubscriptionPlanFeature::query()->firstOrCreate(
                    ['subscription_plan_id' => $plan->id, 'feature_code' => $featureCode],
                    [
                        'feature_value' => $value,
                        'is_implemented' => $isImplemented,
                        'sort_order' => array_search($featureCode, array_keys($planData['features']), true),
                    ],
                );

                if ($feature->is_implemented !== $isImplemented) {
                    $feature->forceFill(['is_implemented' => $isImplemented])->save();
                }
            }
        }
    }
}

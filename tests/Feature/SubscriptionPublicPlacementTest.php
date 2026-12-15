<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanFeature;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionPublicPlacementTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_priority_only_reorders_cafes_with_equal_relevance_and_respects_explicit_sort(): void
    {
        $this->enableRollouts();
        $exact = Cafe::factory()->create([
            'name' => 'Kopi',
            'slug' => 'kopi-exact',
            'latitude' => 1.02,
            'longitude' => 104.0,
        ]);
        $basic = Cafe::factory()->create([
            'name' => 'Kopi Basic',
            'slug' => 'kopi-basic',
            'latitude' => 1.001,
            'longitude' => 104.0,
        ]);
        $pro = $this->proCafe('Kopi Premium', 'kopi-premium', [
            'latitude' => 1.01,
            'longitude' => 104.0,
        ]);

        $this->getJson('/api/cafes?q=kopi')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Kopi')
            ->assertJsonPath('data.1.id', $pro->id)
            ->assertJsonPath('data.2.id', $basic->id);

        $this->getJson('/api/cafes?q=kopi&sort=name')
            ->assertOk()
            ->assertJsonPath('data.1.id', $basic->id)
            ->assertJsonPath('data.2.id', $pro->id);

        $this->getJson('/api/cafes?q=kopi&from_lat=1.0&from_lng=104.0')
            ->assertOk()
            ->assertJsonPath('data.1.id', $pro->id)
            ->assertJsonPath('data.2.id', $basic->id);

        $this->getJson('/api/cafes?q=kopi&sort=distance&from_lat=1.0&from_lng=104.0')
            ->assertOk()
            ->assertJsonPath('data.0.id', $basic->id)
            ->assertJsonPath('data.1.id', $pro->id);

        $this->getJson('/api/v2/cafes?q=kopi&per_page=50')
            ->assertOk()
            ->assertJsonPath('data.0.id', $exact->id)
            ->assertJsonPath('data.1.id', $pro->id)
            ->assertJsonPath('data.2.id', $basic->id);

        $this->getJson('/api/v2/cafes?q=kopi&sort=name&per_page=50')
            ->assertOk()
            ->assertJsonPath('data.1.id', $basic->id)
            ->assertJsonPath('data.2.id', $pro->id);

        $this->getJson('/api/v2/cafes?q=kopi&sort=distance&from_lat=1.0&from_lng=104.0&per_page=50')
            ->assertOk()
            ->assertJsonPath('data.0.id', $basic->id)
            ->assertJsonPath('data.1.id', $pro->id);

        config([
            'subscriptions.entitlements_enabled' => false,
            'subscriptions.features.search_priority' => false,
        ]);

        $this->getJson('/api/v2/cafes?q=kopi&per_page=50')
            ->assertOk()
            ->assertJsonPath('data.1.id', $basic->id)
            ->assertJsonPath('data.2.id', $pro->id);
    }

    public function test_homepage_spotlight_is_labeled_and_does_not_replace_organic_ranking(): void
    {
        $this->enableRollouts();
        $organicCafe = Cafe::factory()->create([
            'name' => 'Organic Top Rated',
            'slug' => 'organic-top-rated',
            'rating' => 4.9,
            'reviews_count' => 20,
        ]);
        $spotlightCafe = $this->proCafe('Pro Spotlight', 'pro-spotlight', ['rating' => 4.2]);

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('homeData.cafes.0.id', $organicCafe->id)
                ->where('homeData.cafes.1.searchPriorityEligible', true)
                ->where('homeData.featured.0.id', $spotlightCafe->id)
                ->where('homeData.featured.0.placement', 'sponsored')
                ->where('homeData.featured.0.isSponsored', true));
    }

    /** @param array<string, mixed> $cafeAttributes */
    private function proCafe(string $name, string $slug, array $cafeAttributes = []): Cafe
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'email_verified_at' => now(),
            'deactivated_at' => null,
        ]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create([
            'name' => $name,
            'slug' => $slug,
            'is_open' => true,
            'verification_status' => 'approved',
            ...$cafeAttributes,
        ]);
        $plan = SubscriptionPlan::factory()->create(['slug' => 'pro']);
        $price = SubscriptionPlanPrice::factory()->for($plan, 'plan')->create([
            'billing_interval' => BillingInterval::MONTHLY,
            'effective_from' => now()->subYear(),
        ]);

        SubscriptionPlanFeature::factory()->for($plan, 'plan')->create([
            'feature_code' => SubscriptionFeatureCode::HOMEPAGE_SPOTLIGHT->value,
            'feature_value' => true,
            'is_implemented' => true,
        ]);
        SubscriptionPlanFeature::factory()->for($plan, 'plan')->create([
            'feature_code' => SubscriptionFeatureCode::SEARCH_PRIORITY->value,
            'feature_value' => true,
            'is_implemented' => true,
        ]);

        Subscription::factory()->for($cafe)->for($price, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subDay(),
            'current_period_ends_at' => now()->addMonth(),
        ]);

        return $cafe;
    }

    private function enableRollouts(): void
    {
        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.homepage_spotlight' => true,
            'subscriptions.features.search_priority' => true,
        ]);
    }
}

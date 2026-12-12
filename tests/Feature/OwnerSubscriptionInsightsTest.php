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
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OwnerSubscriptionInsightsTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_monthly_insights_use_only_paid_completed_orders_for_their_cafe(): void
    {
        $this->enableRollouts();
        $owner = User::factory()->create([
            'role' => 'owner',
            'email_verified_at' => now(),
            'deactivated_at' => null,
        ]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $this->createGrowthSubscription($cafe);
        $categoryId = DB::table('menu_categories')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Kopi',
            'slug' => 'kopi',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $menuItemId = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id,
            'category_id' => $categoryId,
            'name' => 'Manual Brew',
            'price' => '25.50',
            'in_stock' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $paidOrder = $this->createOrder($cafe, 'completed', 'INSIGHTS-PAID');
        DB::table('order_items')->insert([
            'order_id' => $paidOrder,
            'menu_item_id' => $menuItemId,
            'quantity' => 2,
            'unit_price' => '12.75',
            'total_price' => '25.50',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payments')->insert([
            'order_id' => $paidOrder,
            'method' => 'cash',
            'status' => 'paid',
            'amount' => '25.50',
            'paid_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pendingOrder = $this->createOrder($cafe, 'pending', 'INSIGHTS-PENDING');
        DB::table('payments')->insert([
            'order_id' => $pendingOrder,
            'method' => 'cash',
            'status' => 'paid',
            'amount' => '900.00',
            'paid_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherCafe = Cafe::factory()->create();
        $otherPaidOrder = $this->createOrder($otherCafe, 'completed', 'INSIGHTS-OTHER');
        DB::table('payments')->insert([
            'order_id' => $otherPaidOrder,
            'method' => 'cash',
            'status' => 'paid',
            'amount' => '500.00',
            'paid_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('reservations')->insert([
            'cafe_id' => $cafe->id,
            'user_id' => User::factory()->create(['role' => 'visitor'])->id,
            'booking_code' => 'INSIGHTS-RESERVATION',
            'reservation_date' => now()->toDateString(),
            'time_slot' => '13:00',
            'guests' => 2,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->getJson(route('owner.subscription.insights', ['period' => 'monthly']))
            ->assertOk()
            ->assertJsonPath('data.subscription.plan', 'growth')
            ->assertJsonPath('data.report.summary.paidOrders', 1)
            ->assertJsonPath('data.report.summary.verifiedMerchantPayments', '25.50')
            ->assertJsonPath('data.report.summary.averageOrderValue', '25.50')
            ->assertJsonPath('data.report.summary.reservations', 1)
            ->assertJsonPath('data.report.topItems.0.name', 'Manual Brew')
            ->assertJsonPath('data.report.topItems.0.units', 2);
    }

    public function test_owner_cannot_access_weekly_report_without_effective_pro_entitlement(): void
    {
        $this->enableRollouts();
        $owner = User::factory()->create([
            'role' => 'owner',
            'email_verified_at' => now(),
            'deactivated_at' => null,
        ]);
        Cafe::factory()->for($owner, 'owner')->create();

        $this->actingAs($owner)
            ->getJson(route('owner.subscription.insights', ['period' => 'weekly']))
            ->assertPaymentRequired()
            ->assertJsonPath('code', 'subscription_required');
    }

    public function test_non_owner_cannot_access_owner_subscription_insights(): void
    {
        $visitor = User::factory()->create(['role' => 'visitor', 'email_verified_at' => now()]);

        $this->actingAs($visitor)
            ->getJson(route('owner.subscription.insights'))
            ->assertForbidden();
    }

    private function createGrowthSubscription(Cafe $cafe): void
    {
        $plan = SubscriptionPlan::factory()->create(['slug' => 'growth']);
        $price = SubscriptionPlanPrice::factory()->for($plan, 'plan')->create([
            'billing_interval' => BillingInterval::MONTHLY,
            'effective_from' => now()->subYear(),
        ]);
        SubscriptionPlanFeature::factory()->for($plan, 'plan')->create([
            'feature_code' => SubscriptionFeatureCode::MONTHLY_INSIGHTS->value,
            'feature_value' => true,
            'is_implemented' => true,
        ]);

        Subscription::factory()->for($cafe)->for($price, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subDay(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
    }

    private function createOrder(Cafe $cafe, string $status, string $orderCode): int
    {
        return (int) DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id,
            'order_code' => $orderCode,
            'order_type' => 'dine_in',
            'status' => $status,
            'subtotal' => '25.50',
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'total_amount' => '25.50',
            'ordered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function enableRollouts(): void
    {
        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.owner_insights' => true,
        ]);
    }
}

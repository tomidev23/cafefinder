<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class SubscriptionFoundationRollbackGuardTest extends TestCase
{
    private string $originalDefaultConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDefaultConnection = (string) config('database.default');
        config([
            'database.default' => 'subscription_foundation_rollback_test',
            'database.connections.subscription_foundation_rollback_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('subscription_foundation_rollback_test');

        Schema::create('cafes', function (Blueprint $table): void {
            $table->id();
        });

        $this->foundationMigration()->up();
    }

    protected function tearDown(): void
    {
        DB::disconnect('subscription_foundation_rollback_test');
        DB::purge('subscription_foundation_rollback_test');
        config(['database.default' => $this->originalDefaultConnection]);

        parent::tearDown();
    }

    public function test_empty_foundation_and_seeded_catalog_can_be_rolled_back_and_reapplied(): void
    {
        $this->insertCatalog();

        $this->foundationMigration()->down();

        foreach (['subscriptions', 'subscription_plan_features', 'subscription_plan_prices', 'subscription_plans'] as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }

        $this->foundationMigration()->up();

        foreach (['subscriptions', 'subscription_plan_features', 'subscription_plan_prices', 'subscription_plans'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
        $this->assertDatabaseCount('subscriptions', 0);
    }

    public function test_subscription_history_in_every_lifecycle_state_blocks_rollback_before_any_drop(): void
    {
        $priceId = $this->insertCatalog();
        $states = ['pending_payment', 'trialing', 'active', 'past_due', 'expired', 'canceled'];
        $now = now()->utc()->toDateTimeString();

        foreach ($states as $state) {
            $cafeId = DB::table('cafes')->insertGetId([]);
            DB::table('subscriptions')->insert([
                'cafe_id' => $cafeId,
                'subscription_plan_price_id' => $priceId,
                'status' => $state,
                'trial_starts_at' => $state === 'trialing' || $state === 'expired' ? $now : null,
                'trial_ends_at' => $state === 'trialing' || $state === 'expired' ? now()->addDays(14)->utc()->toDateTimeString() : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        try {
            $this->foundationMigration()->down();
            $this->fail('Any subscription lifecycle history must prevent the foundation rollback.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('subscriptions', $exception->getMessage());
        }

        foreach (['subscriptions', 'subscription_plan_features', 'subscription_plan_prices', 'subscription_plans'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Preflight must retain {$table}.");
        }
        $this->assertSame(count($states), DB::table('subscriptions')->count());
        $this->assertSame(1, DB::table('subscription_plans')->count());
        $this->assertSame(1, DB::table('subscription_plan_prices')->count());
    }

    public function test_related_financial_history_blocks_rollback_and_is_reported_explicitly(): void
    {
        $priceId = $this->insertCatalog();
        $now = now()->utc()->toDateTimeString();
        $cafeId = DB::table('cafes')->insertGetId([]);
        $subscriptionId = DB::table('subscriptions')->insertGetId([
            'cafe_id' => $cafeId,
            'subscription_plan_price_id' => $priceId,
            'status' => 'expired',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Schema::create('subscription_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete();
        });
        DB::table('subscription_invoices')->insert(['subscription_id' => $subscriptionId]);

        try {
            $this->foundationMigration()->down();
            $this->fail('Financial references must prevent foundation rollback.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('subscription_invoices', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasTable('subscriptions'));
        $this->assertTrue(Schema::hasTable('subscription_plans'));
        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseCount('subscription_invoices', 1);
    }

    public function test_dependent_migration_schema_must_be_rolled_back_before_foundation(): void
    {
        Schema::create('subscription_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete();
        });

        try {
            $this->foundationMigration()->down();
            $this->fail('Foundation tables cannot be rolled back while dependent migrations remain installed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('dependent subscription migrations', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasTable('subscriptions'));
        $this->assertTrue(Schema::hasTable('subscription_plan_features'));
        $this->assertTrue(Schema::hasTable('subscription_plan_prices'));
        $this->assertTrue(Schema::hasTable('subscription_plans'));
    }

    public function test_subscription_audit_history_blocks_rollback_but_unused_catalog_rows_do_not(): void
    {
        $this->insertCatalog();
        Schema::create('platform_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('action');
            $table->string('target_type');
        });
        DB::table('platform_audit_logs')->insert([
            'action' => 'subscription.trial_started',
            'target_type' => 'App\\Models\\Subscription',
        ]);

        try {
            $this->foundationMigration()->down();
            $this->fail('Subscription audit history must block the rollback.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('platform_audit_logs', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasTable('subscription_plans'));
        $this->assertDatabaseCount('subscription_plans', 1);
    }

    private function insertCatalog(): int
    {
        $timestamp = now()->utc()->toDateTimeString();
        $planId = DB::table('subscription_plans')->insertGetId([
            'slug' => 'starter',
            'name' => 'Starter',
            'eyebrow' => 'Essential',
            'description' => 'Baseline cafe tools.',
            'status' => 'active',
            'sort_order' => 1,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $priceId = DB::table('subscription_plan_prices')->insertGetId([
            'subscription_plan_id' => $planId,
            'currency' => 'IDR',
            'billing_interval' => 'monthly',
            'version' => 1,
            'amount' => 149000,
            'effective_from' => $timestamp,
            'is_available' => true,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        DB::table('subscription_plan_features')->insert([
            'subscription_plan_id' => $planId,
            'feature_code' => 'menu_management',
            'feature_value' => json_encode(true, JSON_THROW_ON_ERROR),
            'is_implemented' => true,
            'sort_order' => 1,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        return $priceId;
    }

    private function foundationMigration(): object
    {
        return require database_path('migrations/2026_12_11_202105_create_subscription_foundation_tables.php');
    }
}

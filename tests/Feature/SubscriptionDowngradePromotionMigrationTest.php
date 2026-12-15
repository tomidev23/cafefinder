<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\Subscription;
use App\Models\SubscriptionDowngradePromotionSelection;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class SubscriptionDowngradePromotionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private ?string $sourceDatabaseName = null;

    private ?string $isolatedDatabaseName = null;

    private ?string $sourceConnectionName = null;

    private string $isolatedConnectionName = 'subscription_downgrade_migration';

    public function createApplication(): Application
    {
        $application = parent::createApplication();
        $this->sourceConnectionName = (string) config('database.default');
        $sourceConnection = (array) config('database.connections.'.$this->sourceConnectionName);

        if (($sourceConnection['driver'] ?? null) !== 'mariadb') {
            return $application;
        }

        $this->sourceDatabaseName = (string) ($sourceConnection['database'] ?? '');

        if (! $application->environment('testing')
            || ! preg_match('/(?:^|_)test(?:_|$)/i', $this->sourceDatabaseName)) {
            throw new RuntimeException('MariaDB migration tests require a disposable database with a test name.');
        }

        $this->isolatedDatabaseName = 'cafe_migration_'.bin2hex(random_bytes(8));
        DB::connection($this->sourceConnectionName)->statement(
            "CREATE DATABASE {$this->isolatedDatabaseName} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
        );

        config([
            'database.connections.'.$this->isolatedConnectionName => [
                ...$sourceConnection,
                'database' => $this->isolatedDatabaseName,
            ],
            'database.default' => $this->isolatedConnectionName,
        ]);
        DB::purge($this->isolatedConnectionName);
        RefreshDatabaseState::$migrated = false;

        return $application;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->isolatedDatabaseName !== null && $this->sourceConnectionName !== null) {
            $this->assertNotSame($this->sourceDatabaseName, $this->isolatedDatabaseName);
            $isolatedDatabaseName = $this->isolatedDatabaseName;
            $isolatedConnectionName = $this->isolatedConnectionName;
            $sourceConnectionName = $this->sourceConnectionName;

            $this->beforeApplicationDestroyed(function () use ($isolatedDatabaseName, $isolatedConnectionName, $sourceConnectionName): void {
                DB::purge($isolatedConnectionName);
                DB::connection($sourceConnectionName)->statement("DROP DATABASE IF EXISTS {$isolatedDatabaseName}");
                RefreshDatabaseState::$migrated = false;
            });
        }

        $this->seed(SubscriptionPlanCatalogSeeder::class);
    }

    public function test_migration_backfills_only_valid_existing_schedule_without_changing_business_fields(): void
    {
        [$owner, $cafe, $subscription, $targetPrice] = $this->scheduledSubscription();
        $originalStatus = $subscription->status->value;
        $originalEffectiveAt = $subscription->scheduled_plan_change_at->toDateTimeString();
        $originalTargetPrice = (int) $subscription->scheduled_subscription_plan_price_id;
        $migration = require database_path('migrations/2026_12_13_085200_add_schedule_key_and_downgrade_promotion_selections_to_subscriptions.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('subscriptions', 'scheduled_plan_change_key'));
        $this->assertFalse(Schema::hasTable('subscription_downgrade_promotion_selections'));

        $migration->up();

        $this->assertTrue(Schema::hasColumn('subscriptions', 'scheduled_plan_change_key'));
        $this->assertTrue(Schema::hasTable('subscription_downgrade_promotion_selections'));
        $this->assertMatchesRegularExpression('/\A[0-9a-f-]{36}\z/i', (string) DB::table('subscriptions')->where('id', $subscription->id)->value('scheduled_plan_change_key'));
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'status' => $originalStatus,
            'scheduled_subscription_plan_price_id' => $originalTargetPrice,
            'scheduled_plan_change_at' => $originalEffectiveAt,
        ]);
        $this->assertSame($targetPrice->id, (int) DB::table('subscriptions')->where('id', $subscription->id)->value('scheduled_subscription_plan_price_id'));
        $this->assertDatabaseCount('subscription_downgrade_promotion_selections', 0);
        $this->assertSame($owner->id, $cafe->owner_id);
    }

    public function test_inconsistent_legacy_schedule_aborts_before_schema_or_subscription_changes(): void
    {
        [, , $subscription] = $this->scheduledSubscription();
        $migration = require database_path('migrations/2026_12_13_085200_add_schedule_key_and_downgrade_promotion_selections_to_subscriptions.php');
        $migration->down();
        DB::table('subscriptions')->where('id', $subscription->id)->update([
            'scheduled_plan_change_at' => now()->addDays(20),
        ]);

        try {
            $migration->up();
            $this->fail('An inconsistent schedule must be reported instead of receiving an identity silently.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString((string) $subscription->id, $exception->getMessage());
            $this->assertFalse(Schema::hasColumn('subscriptions', 'scheduled_plan_change_key'));
            $this->assertFalse(Schema::hasTable('subscription_downgrade_promotion_selections'));
            $this->assertSame('active', DB::table('subscriptions')->where('id', $subscription->id)->value('status'));
        }
    }

    public function test_legacy_schedule_to_same_or_higher_plan_is_not_backfilled_as_a_downgrade(): void
    {
        [, , $subscription] = $this->scheduledSubscription();
        $migration = require database_path('migrations/2026_12_13_085200_add_schedule_key_and_downgrade_promotion_selections_to_subscriptions.php');
        $migration->down();
        DB::table('subscriptions')->where('id', $subscription->id)->update([
            'scheduled_subscription_plan_price_id' => $subscription->subscription_plan_price_id,
        ]);

        try {
            $migration->up();
            $this->fail('Only an actual lower plan may receive a backfilled downgrade identity.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString((string) $subscription->id, $exception->getMessage());
            $this->assertFalse(Schema::hasColumn('subscriptions', 'scheduled_plan_change_key'));
            $this->assertSame(
                (int) $subscription->subscription_plan_price_id,
                (int) DB::table('subscriptions')->where('id', $subscription->id)->value('scheduled_subscription_plan_price_id'),
            );
        }
    }

    public function test_constraints_enforce_schedule_key_uniqueness_selection_uniqueness_and_foreign_keys(): void
    {
        [, $cafe, $subscription] = $this->scheduledSubscription();
        $promotion = CafePromotion::factory()->create(['cafe_id' => $cafe->id]);
        [, $secondCafe, $secondSubscription] = $this->scheduledSubscription();
        $scheduleKey = (string) str()->uuid();
        DB::table('subscriptions')->where('id', $subscription->id)->update([
            'scheduled_plan_change_key' => $scheduleKey,
        ]);
        DB::table('subscriptions')->where('id', $secondSubscription->id)->update([
            'scheduled_plan_change_key' => (string) str()->uuid(),
        ]);
        $first = [
            'subscription_id' => $subscription->id,
            'schedule_key' => $scheduleKey,
            'cafe_promotion_id' => $promotion->id,
            'selected_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        DB::table('subscription_downgrade_promotion_selections')->insert($first);

        try {
            DB::table('subscription_downgrade_promotion_selections')->insert($first);
            $this->fail('A schedule cannot select the same promotion twice.');
        } catch (QueryException) {
            $this->assertDatabaseCount('subscription_downgrade_promotion_selections', 1);
        }

        try {
            DB::table('subscriptions')->where('id', $secondSubscription->id)->update([
                'scheduled_plan_change_key' => $scheduleKey,
            ]);
            $this->fail('Schedule keys must be unique across subscriptions.');
        } catch (QueryException) {
            $this->assertSame($scheduleKey, $subscription->fresh()->scheduled_plan_change_key);
        }

        try {
            DB::table('subscription_downgrade_promotion_selections')->insert([
                ...$first,
                'cafe_promotion_id' => 999999,
            ]);
            $this->fail('Selection history must reference an existing promotion.');
        } catch (QueryException) {
            $this->assertDatabaseCount('subscription_downgrade_promotion_selections', 1);
        }
    }

    public function test_rollback_checks_selection_history_before_dropping_either_schema_component(): void
    {
        [$owner, $cafe, $subscription] = $this->scheduledSubscription();
        $promotion = CafePromotion::factory()->create(['cafe_id' => $cafe->id]);
        $scheduleKey = (string) str()->uuid();
        DB::table('subscriptions')->where('id', $subscription->id)->update([
            'scheduled_plan_change_key' => $scheduleKey,
        ]);
        $subscription->refresh();
        (new SubscriptionDowngradePromotionSelection)->forceFill([
            'subscription_id' => $subscription->id,
            'schedule_key' => $subscription->scheduled_plan_change_key,
            'cafe_promotion_id' => $promotion->id,
            'selected_by' => $owner->id,
            'selected_at' => now(),
        ])->save();
        $migration = require database_path('migrations/2026_12_13_085200_add_schedule_key_and_downgrade_promotion_selections_to_subscriptions.php');

        try {
            $migration->down();
            $this->fail('Migration rollback must preserve schedule and owner-selection history.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('history exists', $exception->getMessage());
            $this->assertTrue(Schema::hasColumn('subscriptions', 'scheduled_plan_change_key'));
            $this->assertTrue(Schema::hasTable('subscription_downgrade_promotion_selections'));
            $this->assertDatabaseCount('subscription_downgrade_promotion_selections', 1);
        }
    }

    /** @return array{User, Cafe, Subscription, SubscriptionPlanPrice} */
    private function scheduledSubscription(): array
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now(), 'deactivated_at' => null]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $current = SubscriptionPlanPrice::query()->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->where('billing_interval', BillingInterval::MONTHLY->value)->firstOrFail();
        $target = SubscriptionPlanPrice::query()->whereHas('plan', fn ($query) => $query->where('slug', 'growth'))
            ->where('billing_interval', BillingInterval::MONTHLY->value)->firstOrFail();
        $periodEnd = now()->addDays(10)->startOfSecond();
        $subscription = Subscription::factory()->for($cafe)->for($current, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subMonthNoOverflow(),
            'current_period_ends_at' => $periodEnd,
            'scheduled_subscription_plan_price_id' => $target->id,
            'scheduled_plan_change_at' => $periodEnd,
            'scheduled_plan_change_key' => null,
            'cancel_at_period_end' => false,
        ]);

        return [$owner, $cafe, $subscription, $target];
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SCHEDULED_CHECK = 'subscriptions_scheduled_change_check';

    private const ANCHOR_CHECK = 'subscriptions_billing_anchor_day_check';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->unsignedTinyInteger('billing_anchor_day')->nullable();
            $table->foreignId('scheduled_subscription_plan_price_id')
                ->nullable()
                ->constrained('subscription_plan_prices')
                ->restrictOnDelete();
            $table->timestamp('scheduled_plan_change_at')->nullable();
            $table->index(['status', 'trial_ends_at'], 'subscriptions_status_trial_index');
            $table->index(['scheduled_plan_change_at', 'id'], 'subscriptions_scheduled_plan_change_index');
        });

        $this->addConstraints();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $hasValues = DB::table('subscriptions')
            ->whereNotNull('billing_anchor_day')
            ->orWhereNotNull('scheduled_subscription_plan_price_id')
            ->orWhereNotNull('scheduled_plan_change_at')
            ->exists();

        if ($hasValues) {
            throw new RuntimeException(
                'Cannot roll back subscription billing fields while anchor or scheduled plan-change data exists. Export or migrate the data first.',
            );
        }

        $this->dropConstraints();

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropIndex('subscriptions_status_trial_index');
            $table->dropIndex('subscriptions_scheduled_plan_change_index');
            $table->dropForeign(['scheduled_subscription_plan_price_id']);
            $table->dropColumn([
                'billing_anchor_day',
                'scheduled_subscription_plan_price_id',
                'scheduled_plan_change_at',
            ]);
        });
    }

    private function addConstraints(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            $predicate = 'NOT ((NEW.scheduled_subscription_plan_price_id IS NULL AND NEW.scheduled_plan_change_at IS NULL) OR (NEW.scheduled_subscription_plan_price_id IS NOT NULL AND NEW.scheduled_plan_change_at IS NOT NULL)) OR (NEW.billing_anchor_day IS NOT NULL AND (NEW.billing_anchor_day < 1 OR NEW.billing_anchor_day > 31))';
            DB::unprepared("CREATE TRIGGER subscriptions_billing_fields_insert_check BEFORE INSERT ON subscriptions WHEN {$predicate} BEGIN SELECT RAISE(ABORT, 'Invalid subscription billing fields'); END");
            DB::unprepared("CREATE TRIGGER subscriptions_billing_fields_update_check BEFORE UPDATE OF billing_anchor_day, scheduled_subscription_plan_price_id, scheduled_plan_change_at ON subscriptions WHEN {$predicate} BEGIN SELECT RAISE(ABORT, 'Invalid subscription billing fields'); END");

            return;
        }

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException("Unsupported database driver for subscription billing constraints: {$driver}.");
        }

        DB::statement('ALTER TABLE subscriptions ADD CONSTRAINT '.self::SCHEDULED_CHECK.' CHECK ((scheduled_subscription_plan_price_id IS NULL AND scheduled_plan_change_at IS NULL) OR (scheduled_subscription_plan_price_id IS NOT NULL AND scheduled_plan_change_at IS NOT NULL))');
        DB::statement('ALTER TABLE subscriptions ADD CONSTRAINT '.self::ANCHOR_CHECK.' CHECK (billing_anchor_day IS NULL OR billing_anchor_day BETWEEN 1 AND 31)');
    }

    private function dropConstraints(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS subscriptions_billing_fields_insert_check');
            DB::unprepared('DROP TRIGGER IF EXISTS subscriptions_billing_fields_update_check');

            return;
        }

        DB::statement('ALTER TABLE subscriptions DROP CONSTRAINT '.self::SCHEDULED_CHECK);
        DB::statement('ALTER TABLE subscriptions DROP CONSTRAINT '.self::ANCHOR_CHECK);
    }
};

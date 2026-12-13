<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->assertScheduledChangesAreConsistent();

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->uuid('scheduled_plan_change_key')->nullable()->unique('subscriptions_scheduled_change_key_unique');
        });

        Schema::create('subscription_downgrade_promotion_selections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_id');
            $table->uuid('schedule_key');
            $table->foreignId('cafe_promotion_id');
            $table->foreignId('selected_by')->nullable();
            $table->timestamp('selected_at');
            $table->timestamp('deselected_at')->nullable();
            $table->timestamps();

            $table->foreign('subscription_id', 'downgrade_selection_subscription_fk')
                ->references('id')->on('subscriptions')->restrictOnDelete();
            $table->foreign('cafe_promotion_id', 'downgrade_selection_promotion_fk')
                ->references('id')->on('cafe_promotions')->restrictOnDelete();
            $table->foreign('selected_by', 'downgrade_selection_actor_fk')
                ->references('id')->on('users')->nullOnDelete();

            $table->unique(
                ['subscription_id', 'schedule_key', 'cafe_promotion_id'],
                'subscription_downgrade_selection_unique',
            );
            $table->index(
                ['subscription_id', 'schedule_key', 'deselected_at'],
                'subscription_downgrade_selection_current_index',
            );
            $table->index('cafe_promotion_id', 'subscription_downgrade_selection_promotion_index');
            $table->index('selected_by', 'subscription_downgrade_selection_actor_index');
        });

        DB::table('subscriptions')
            ->whereNotNull('scheduled_subscription_plan_price_id')
            ->orderBy('id')
            ->select(['id'])
            ->chunkById(100, function ($subscriptions): void {
                foreach ($subscriptions as $subscription) {
                    DB::table('subscriptions')->where('id', $subscription->id)
                        ->whereNull('scheduled_plan_change_key')
                        ->update(['scheduled_plan_change_key' => (string) Str::uuid()]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $hasSelections = Schema::hasTable('subscription_downgrade_promotion_selections')
            && DB::table('subscription_downgrade_promotion_selections')->exists();
        $hasScheduleKeys = Schema::hasColumn('subscriptions', 'scheduled_plan_change_key')
            && DB::table('subscriptions')->whereNotNull('scheduled_plan_change_key')->exists();

        if ($hasSelections || $hasScheduleKeys) {
            throw new RuntimeException(
                'Cannot roll back persistent downgrade selections while schedule or owner-selection history exists.',
            );
        }

        Schema::dropIfExists('subscription_downgrade_promotion_selections');

        if (Schema::hasColumn('subscriptions', 'scheduled_plan_change_key')) {
            Schema::table('subscriptions', function (Blueprint $table): void {
                $table->dropUnique('subscriptions_scheduled_change_key_unique');
                $table->dropColumn('scheduled_plan_change_key');
            });
        }
    }

    private function assertScheduledChangesAreConsistent(): void
    {
        $invalid = DB::table('subscriptions as subscriptions')
            ->leftJoin('subscription_plan_prices as current_prices', 'current_prices.id', '=', 'subscriptions.subscription_plan_price_id')
            ->leftJoin('subscription_plan_prices as target_prices', 'target_prices.id', '=', 'subscriptions.scheduled_subscription_plan_price_id')
            ->leftJoin('subscription_plans as current_plans', 'current_plans.id', '=', 'current_prices.subscription_plan_id')
            ->leftJoin('subscription_plans as target_plans', 'target_plans.id', '=', 'target_prices.subscription_plan_id')
            ->where(function (Builder $query): void {
                $query->where(function (Builder $scheduled): void {
                    $scheduled->whereNotNull('subscriptions.scheduled_subscription_plan_price_id')
                        ->orWhereNotNull('subscriptions.scheduled_plan_change_at');
                })->where(function (Builder $invalid): void {
                    $invalid->whereNull('subscriptions.scheduled_subscription_plan_price_id')
                        ->orWhereNull('subscriptions.scheduled_plan_change_at')
                        ->orWhereNull('subscriptions.current_period_ends_at')
                        ->orWhereColumn('subscriptions.scheduled_plan_change_at', '<>', 'subscriptions.current_period_ends_at')
                        ->orWhere('subscriptions.cancel_at_period_end', true)
                        ->orWhereNotIn('subscriptions.status', ['active', 'past_due', 'expired'])
                        ->orWhereNull('current_prices.id')
                        ->orWhereNull('target_prices.id')
                        ->orWhereNull('current_plans.id')
                        ->orWhereNull('target_plans.id')
                        ->orWhereColumn('target_plans.sort_order', '>=', 'current_plans.sort_order')
                        ->orWhereColumn('target_prices.billing_interval', '<>', 'current_prices.billing_interval');
                });
            })
            ->orderBy('subscriptions.id')
            ->limit(20)
            ->pluck('subscriptions.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($invalid !== []) {
            throw new RuntimeException(
                'Cannot backfill schedule keys for inconsistent subscriptions: '.implode(', ', $invalid).'. Reconcile them before applying this migration; no subscription fields were changed.',
            );
        }
    }
};

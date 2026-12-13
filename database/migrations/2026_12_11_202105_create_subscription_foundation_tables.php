<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name', 80);
            $table->string('eyebrow', 120);
            $table->text('description');
            $table->string('status', 16)->default('active');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['status', 'sort_order']);
        });

        Schema::create('subscription_plan_prices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->char('currency', 3)->default('IDR');
            $table->string('billing_interval', 16);
            $table->unsignedSmallInteger('version');
            $table->unsignedBigInteger('amount');
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->boolean('is_available')->default(true);
            $table->timestamps();

            $table->unique(
                ['subscription_plan_id', 'currency', 'billing_interval', 'version'],
                'subscription_plan_prices_version_unique',
            );
            $table->index(
                ['subscription_plan_id', 'billing_interval', 'is_available', 'effective_from'],
                'subscription_plan_prices_current_index',
            );
        });

        Schema::create('subscription_plan_features', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->string('feature_code', 64);
            $table->json('feature_value');
            $table->boolean('is_implemented')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(
                ['subscription_plan_id', 'feature_code'],
                'subscription_plan_features_code_unique',
            );
            $table->index(['subscription_plan_id', 'is_implemented', 'sort_order'], 'subscription_plan_features_display_index');
        });

        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cafe_id')->constrained('cafes')->restrictOnDelete();
            $table->unsignedBigInteger('effective_cafe_id')->nullable()->storedAs(
                "CASE WHEN status IN ('pending_payment', 'trialing', 'active', 'past_due') THEN cafe_id ELSE NULL END",
            );
            $table->foreignId('subscription_plan_price_id')
                ->constrained('subscription_plan_prices')->restrictOnDelete();
            $table->string('status', 24);
            $table->timestamp('current_period_starts_at')->nullable();
            $table->timestamp('current_period_ends_at')->nullable();
            $table->timestamp('trial_starts_at')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('grace_period_ends_at')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('cancellation_scheduled_at')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->unique('effective_cafe_id', 'subscriptions_effective_cafe_unique');
            $table->index(['cafe_id', 'status'], 'subscriptions_cafe_status_index');
            $table->index(['status', 'current_period_ends_at'], 'subscriptions_status_period_index');
            $table->index(['status', 'grace_period_ends_at'], 'subscriptions_status_grace_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $historyTables = [
            'subscriptions',
            'subscription_downgrade_promotion_selections',
            'subscription_webhook_events',
            'subscription_payments',
            'subscription_invoices',
        ];
        $history = [];

        foreach ($historyTables as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                $history[] = $table;
            }
        }

        if (Schema::hasTable('platform_audit_logs') && DB::table('platform_audit_logs')
            ->where(function (Builder $query): void {
                $query->where('action', 'like', 'subscription.%')
                    ->orWhere('target_type', 'like', '%Subscription%');
            })
            ->exists()) {
            $history[] = 'platform_audit_logs(subscription history)';
        }

        if ($history !== []) {
            throw new RuntimeException(
                'Subscription foundation rollback refused; historical subscription or financial records exist in: '
                .implode(', ', $history).'. Preserve them and use a forward-fix strategy.',
            );
        }

        $dependentTables = array_values(array_filter([
            'subscription_downgrade_promotion_selections',
            'subscription_webhook_events',
            'subscription_payments',
            'subscription_invoices',
        ], fn (string $table): bool => Schema::hasTable($table)));

        if ($dependentTables !== []) {
            throw new RuntimeException(
                'Subscription foundation rollback refused; dependent subscription migrations must be rolled back first: '
                .implode(', ', $dependentTables).'.',
            );
        }

        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('subscription_plan_features');
        Schema::dropIfExists('subscription_plan_prices');
        Schema::dropIfExists('subscription_plans');
    }
};

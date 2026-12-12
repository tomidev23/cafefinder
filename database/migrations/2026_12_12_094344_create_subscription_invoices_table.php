<?php

use Illuminate\Database\Migrations\Migration;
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
        Schema::create('subscription_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cafe_id')->constrained('cafes')->restrictOnDelete();
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('subscription_plan_price_id')->constrained('subscription_plan_prices')->restrictOnDelete();
            $table->string('invoice_number', 40)->unique();
            $table->string('idempotency_key', 100);
            $table->string('cycle_key', 120);
            $table->string('purpose', 32);
            $table->string('status', 32)->default('issued');
            $table->string('plan_slug_snapshot', 64);
            $table->string('plan_name_snapshot', 80);
            $table->unsignedSmallInteger('price_version_snapshot');
            $table->string('billing_interval', 16);
            $table->char('currency', 3)->default('IDR');
            $table->unsignedBigInteger('subtotal_amount');
            $table->unsignedInteger('tax_rate_basis_points');
            $table->unsignedBigInteger('tax_amount');
            $table->unsignedBigInteger('total_amount');
            $table->timestamp('period_starts_at')->nullable();
            $table->timestamp('period_ends_at')->nullable();
            $table->timestamp('issued_at');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['cafe_id', 'idempotency_key'], 'subscription_invoices_idempotency_unique');
            $table->unique(['subscription_id', 'cycle_key'], 'subscription_invoices_cycle_unique');
            $table->index(['status', 'expires_at'], 'subscription_invoices_status_expiry_index');
            $table->index(['cafe_id', 'issued_at'], 'subscription_invoices_cafe_issued_index');
            $table->index(['subscription_id', 'issued_at'], 'subscription_invoices_subscription_issued_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('subscription_invoices')->exists()) {
            throw new RuntimeException('Subscription invoices contain financial history; export or retain them before rollback.');
        }

        Schema::dropIfExists('subscription_invoices');
    }
};

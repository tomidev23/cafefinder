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
        Schema::create('subscription_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_invoice_id')->constrained('subscription_invoices')->restrictOnDelete();
            $table->foreignId('applied_subscription_id')->nullable()->constrained('subscriptions')->restrictOnDelete();
            $table->string('reference', 40)->unique();
            $table->string('provider', 24)->default('midtrans');
            $table->string('provider_order_id', 50)->unique();
            $table->string('provider_transaction_id', 100)->nullable()->unique();
            $table->string('idempotency_key', 100)->unique();
            $table->string('payment_method', 24);
            $table->char('currency', 3)->default('IDR');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('provider_amount')->nullable();
            $table->char('provider_currency', 3)->nullable();
            $table->string('status', 32)->default('creating');
            $table->string('application_status', 32)->default('pending');
            $table->text('checkout_url')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('subscription_applied_at')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestamps();

            $table->index(['subscription_invoice_id', 'status'], 'subscription_payments_invoice_status_index');
            $table->index(['status', 'expires_at'], 'subscription_payments_status_expiry_index');
            $table->index(['application_status', 'verified_at'], 'subscription_payments_application_index');
            $table->index(['applied_subscription_id', 'subscription_applied_at'], 'subscription_payments_applied_subscription_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('subscription_payments')->exists()) {
            throw new RuntimeException('Subscription payment history exists; retain financial records before rollback.');
        }

        Schema::dropIfExists('subscription_payments');
    }
};

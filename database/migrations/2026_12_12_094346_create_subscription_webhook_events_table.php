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
        Schema::create('subscription_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 24)->default('midtrans');
            $table->char('event_fingerprint', 64);
            $table->string('verification_status', 16);
            $table->string('processing_status', 24)->default('received');
            $table->foreignId('subscription_payment_id')->nullable()
                ->constrained('subscription_payments')->restrictOnDelete();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_fingerprint'], 'subscription_webhook_provider_fingerprint_unique');
            $table->index(['processing_status', 'received_at'], 'subscription_webhook_processing_index');
            $table->index(['subscription_payment_id', 'received_at'], 'subscription_webhook_payment_received_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('subscription_webhook_events')->exists()) {
            throw new RuntimeException('Subscription webhook audit history exists; retain it before rollback.');
        }

        Schema::dropIfExists('subscription_webhook_events');
    }
};

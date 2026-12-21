<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->unique(['id', 'cafe_id']);
        });
        Schema::table('pos_sessions', function (Blueprint $table): void {
            $table->unique(['id', 'cafe_id']);
        });
        Schema::create('order_obligations', function (Blueprint $table): void {
            $table->unsignedBigInteger('order_id')->primary();
            $table->foreignId('cafe_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('pos_session_id')->nullable();
            $table->unsignedBigInteger('total_minor');
            $table->timestamp('created_at');
            $table->timestamp('finalized_at')->nullable();
            $table->foreign(['order_id', 'cafe_id'])->references(['id', 'cafe_id'])->on('orders')->restrictOnDelete();
            $table->foreign(['pos_session_id', 'cafe_id'])->references(['id', 'cafe_id'])->on('pos_sessions')->restrictOnDelete();
            $table->index(['pos_session_id', 'finalized_at']);
        });
        Schema::create('order_payment_instructions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('order_obligations', 'order_id')->restrictOnDelete();
            $table->uuid('reference')->unique();
            $table->string('merchant_namespace');
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 24);
            $table->timestamp('created_at');
            $table->timestamp('expires_at');
            $table->timestamp('closed_at')->nullable();
            $table->index(['order_id', 'status']);
        });
        Schema::create('order_funding_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('order_obligations', 'order_id')->restrictOnDelete();
            $table->foreignId('instruction_id')->nullable()->constrained('order_payment_instructions')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('reference')->unique();
            $table->string('source', 32);
            $table->unsignedBigInteger('observed_minor');
            $table->unsignedBigInteger('applied_minor');
            $table->unsignedBigInteger('cash_change_minor')->default(0);
            $table->bigInteger('drawer_delta_minor')->default(0);
            $table->string('provider_reference')->nullable();
            $table->timestamp('provider_paid_at')->nullable();
            $table->char('merchant_transaction_key', 64)->nullable()->unique();
            $table->string('exception_reason')->nullable();
            $table->timestamp('created_at');
            $table->index(['order_id', 'exception_reason']);
        });
    }

    public function down(): void
    {
        if (DB::table('order_obligations')->exists()) {
            throw new RuntimeException('Financial obligations must be retained.');
        }
        Schema::drop('order_funding_entries');
        Schema::drop('order_payment_instructions');
        Schema::drop('order_obligations');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['id', 'cafe_id']);
        });
        Schema::table('pos_sessions', function (Blueprint $table): void {
            $table->dropUnique(['id', 'cafe_id']);
        });
    }
};

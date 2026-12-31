<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_subscription_receiving_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('bank_name', 100);
            $table->text('account_number');
            $table->string('account_holder_name', 120);
            $table->text('instructions');
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'psra_creator_fk')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('manual_subscription_payment_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_invoice_id')->constrained('subscription_invoices', 'id', 'mps_invoice_fk')->restrictOnDelete();
            $table->foreignId('subscription_payment_id')->unique('mps_payment_unique')->constrained('subscription_payments', 'id', 'mps_payment_fk')->restrictOnDelete();
            $table->foreignId('owner_id')->constrained('users', 'id', 'mps_owner_fk')->restrictOnDelete();
            $table->foreignId('cafe_id')->constrained('cafes', 'id', 'mps_cafe_fk')->restrictOnDelete();
            $table->foreignId('receiving_account_id')->constrained('platform_subscription_receiving_accounts', 'id', 'mps_account_fk')->restrictOnDelete();
            $table->string('bank_name_snapshot', 100);
            $table->text('account_number_snapshot');
            $table->string('account_holder_name_snapshot', 120);
            $table->text('instructions_snapshot');
            $table->string('transfer_reference', 120);
            $table->date('transfer_date');
            $table->unsignedBigInteger('transferred_amount');
            $table->string('proof_key', 255);
            $table->string('status', 32)->default('pending_verification')->index();
            $table->string('bank_transaction_reference', 120)->nullable()->unique('mps_bank_tx_unique');
            $table->foreignId('verified_by')->nullable()->constrained('users', 'id', 'mps_verifier_fk')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('verification_reason')->nullable();
            $table->timestamps();
            $table->index(['subscription_invoice_id', 'status'], 'manual_payment_invoice_status_index');
            $table->index(['cafe_id', 'owner_id'], 'manual_payment_tenant_owner_index');
        });
    }

    public function down(): void
    {
        if (DB::table('manual_subscription_payment_submissions')->exists()
            || DB::table('platform_subscription_receiving_accounts')->exists()) {
            throw new RuntimeException('Manual subscription payment history exists; retain financial records before rollback.');
        }

        Schema::dropIfExists('manual_subscription_payment_submissions');
        Schema::dropIfExists('platform_subscription_receiving_accounts');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cafe_merchant_payment_profiles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('cafe_id')->constrained()->restrictOnDelete();
            $table->foreignId('declared_by')->constrained('users')->restrictOnDelete();
            $table->char('identity_fingerprint', 64);
            $table->string('provider_label', 100);
            $table->string('registered_merchant_name', 160);
            $table->string('outlet_label', 120)->nullable();
            $table->string('merchant_identifier', 120)->nullable();
            $table->string('ownership_status', 24)->default('unverified');
            $table->timestamp('owner_declared_at');
            $table->unsignedSmallInteger('declaration_version')->default(1);
            $table->string('provider_authorization_status', 24)->default('unproven');
            $table->timestamps();

            $table->unique(['cafe_id', 'id'], 'merchant_profiles_cafe_id_unique');
            $table->unique(['cafe_id', 'identity_fingerprint'], 'merchant_profiles_identity_fingerprint_unique');
            $table->index(['cafe_id', 'created_at'], 'merchant_profiles_cafe_created_index');
        });

        Schema::create('merchant_qris_instruments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('cafe_id')->constrained()->restrictOnDelete();
            $table->ulid('merchant_profile_id');
            $table->unsignedInteger('instrument_version');
            $table->string('storage_disk', 64);
            $table->string('object_key', 255);
            $table->string('mime_type', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->char('image_sha256', 64);
            $table->char('payload_sha256', 64)->nullable();
            $table->string('structural_validation_status', 24)->default('pending');
            $table->string('configuration_status', 24)->default('candidate');
            $table->unsignedBigInteger('current_cafe_id')->nullable();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('owner_declared_at');
            $table->foreignId('activated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->ulid('replaced_by_id')->nullable();
            $table->timestamps();

            $table->unique(['merchant_profile_id', 'instrument_version'], 'merchant_qris_profile_version_unique');
            $table->unique(['storage_disk', 'object_key'], 'merchant_qris_storage_key_unique');
            $table->unique('current_cafe_id', 'merchant_qris_one_current_per_cafe_unique');
            $table->unique(['cafe_id', 'id'], 'merchant_qris_cafe_id_unique');
            $table->unique(['merchant_profile_id', 'id'], 'merchant_qris_profile_id_unique');

            $table->foreign(['cafe_id', 'merchant_profile_id'], 'merchant_qris_profile_tenant_foreign')
                ->references(['cafe_id', 'id'])
                ->on('cafe_merchant_payment_profiles')
                ->restrictOnDelete();
            $table->foreign('current_cafe_id', 'merchant_qris_current_cafe_foreign')
                ->references('id')->on('cafes')->restrictOnDelete();
            $table->foreign(['cafe_id', 'replaced_by_id'], 'merchant_qris_replacement_cafe_foreign')
                ->references(['cafe_id', 'id'])
                ->on('merchant_qris_instruments')
                ->restrictOnDelete();
            $table->index(['cafe_id', 'configuration_status', 'created_at'], 'merchant_qris_cafe_status_index');
        });

        Schema::create('merchant_payment_configuration_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('cafe_id')->constrained()->restrictOnDelete();
            $table->ulid('merchant_profile_id');
            $table->ulid('merchant_qris_instrument_id')->nullable();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('event_code', 48);
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');

            $table->foreign(['cafe_id', 'merchant_profile_id'], 'merchant_config_events_profile_tenant_foreign')
                ->references(['cafe_id', 'id'])
                ->on('cafe_merchant_payment_profiles')
                ->restrictOnDelete();
            $table->foreign(['merchant_profile_id', 'merchant_qris_instrument_id'], 'merchant_config_events_instrument_profile_foreign')
                ->references(['merchant_profile_id', 'id'])
                ->on('merchant_qris_instruments')
                ->restrictOnDelete();
            $table->index(['cafe_id', 'created_at'], 'merchant_config_events_cafe_created_index');
        });
    }

    public function down(): void
    {
        $hasHistory = (Schema::hasTable('merchant_payment_configuration_events')
                && DB::table('merchant_payment_configuration_events')->exists())
            || (Schema::hasTable('merchant_qris_instruments') && DB::table('merchant_qris_instruments')->exists())
            || (Schema::hasTable('cafe_merchant_payment_profiles') && DB::table('cafe_merchant_payment_profiles')->exists());

        if ($hasHistory) {
            throw new RuntimeException('Merchant QRIS configuration history exists; refusing destructive rollback.');
        }

        Schema::dropIfExists('merchant_payment_configuration_events');
        Schema::dropIfExists('merchant_qris_instruments');
        Schema::dropIfExists('cafe_merchant_payment_profiles');
    }
};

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
        Schema::table('media_asset_variants', function (Blueprint $table): void {
            $table->unique(
                ['cafe_id', 'media_asset_id', 'id'],
                'media_variants_cafe_asset_variant_unique',
            );
        });

        Schema::create('media_cleanup_candidates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('disk', 64);
            $table->string('object_key', 512);
            $table->char('object_key_hash', 64);
            $table->string('kind', 32);
            $table->unsignedBigInteger('cafe_id')->nullable();
            $table->ulid('media_asset_id')->nullable();
            $table->ulid('media_asset_variant_id')->nullable();
            $table->ulid('staging_operation_id')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('eligible_after')->nullable();
            $table->string('state', 20)->default('observed');
            $table->ulid('claim_token')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('claim_expires_at')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('last_error_class', 160)->nullable();
            $table->timestamps();

            $table->unique(['disk', 'object_key_hash'], 'media_cleanup_disk_key_hash_unique');
            $table->index(['state', 'eligible_after', 'id'], 'media_cleanup_state_eligible_index');
            $table->index(['kind', 'first_seen_at'], 'media_cleanup_kind_first_seen_index');
            $table->index(['cafe_id', 'state'], 'media_cleanup_tenant_state_index');
            $table->index('staging_operation_id', 'media_cleanup_staging_operation_index');

            $table->foreign(['cafe_id', 'media_asset_id'], 'media_cleanup_tenant_asset_foreign')
                ->references(['cafe_id', 'id'])
                ->on('media_assets')
                ->restrictOnDelete();
            $table->foreign(['cafe_id', 'media_asset_id', 'media_asset_variant_id'], 'media_cleanup_variant_tenant_foreign')
                ->references(['cafe_id', 'media_asset_id', 'id'])
                ->on('media_asset_variants')
                ->restrictOnDelete();
        });

        Schema::create('media_cleanup_attempts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('run_id');
            $table->ulid('candidate_id');
            $table->ulid('claim_token');
            $table->string('outcome', 20)->default('started');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedBigInteger('bytes_reclaimed')->nullable();
            $table->string('error_class', 160)->nullable();
            $table->timestamps();

            $table->foreign('candidate_id', 'media_cleanup_attempt_candidate_foreign')
                ->references('id')
                ->on('media_cleanup_candidates')
                ->restrictOnDelete();
            $table->unique('claim_token', 'media_cleanup_attempt_claim_token_unique');
            $table->index(['run_id', 'outcome'], 'media_cleanup_attempt_run_outcome_index');
            $table->index(['candidate_id', 'started_at'], 'media_cleanup_attempt_candidate_time_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if ((Schema::hasTable('media_cleanup_attempts') && DB::table('media_cleanup_attempts')->exists())
            || (Schema::hasTable('media_cleanup_candidates') && DB::table('media_cleanup_candidates')->exists())) {
            throw new RuntimeException('Media cleanup observations or audit history exist; refusing destructive rollback.');
        }

        Schema::dropIfExists('media_cleanup_attempts');
        Schema::dropIfExists('media_cleanup_candidates');

        Schema::table('media_asset_variants', function (Blueprint $table): void {
            $table->dropUnique('media_variants_cafe_asset_variant_unique');
        });
    }
};
